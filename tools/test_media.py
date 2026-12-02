#!/usr/bin/env python3
"""Read-only API checks for the v1.2 media library (through the SSH tunnel)."""
import requests, sys

BASE = 'http://127.0.0.1:18080/plugins/tanknas/api.php'
s = requests.Session()

def get(action, **p):
    r = s.get(BASE, params={'action': action, **p}, timeout=120)
    j = r.json()
    assert j.get('ok'), (action, j)
    return j['data'], r

def main():
    st, _ = get('media.status')
    assert st['total'] > 0
    print('status:', st['total'], 'images', st['images'], 'raw', st['raw'], 'videos', st['videos'], 'db', st['db_mb'])
    tree, _ = get('media.tree', parent='/mnt/user')
    assert tree['total'] == st['total'] == sum(n['total'] for n in tree['nodes'])
    assert all('/appdata/' not in n['path'] for n in tree['nodes'])
    print('tree root:', len(tree['nodes']), 'shares, total', tree['total'])
    folder_path = '/mnt/user/publicaccess/wppbackup'
    folder, _ = get('media.folder', path=folder_path)
    br, _ = get('media.breadcrumb', path=folder_path)
    assert br['nodes'][-1]['path'] == folder_path
    kids, _ = get('media.tree', parent=folder_path)
    assert folder['total'] == folder['direct_total'] + sum(n['total'] for n in kids['nodes'])
    print('folder:', folder['name'], folder['total'], 'children', len(kids['nodes']), 'direct', folder['direct_total'])
    facets, _ = get('media.facets', dir=folder_path)
    assert facets['total'] == folder['total']
    assert sum(y['count'] for y in facets['years']) == folder['total']
    mon = next((m for m in facets['months'] if m['year'] == 2025 and m['month'] == 12), None)
    if mon:
        days, _ = get('media.facets', dir=folder_path, year=2025, month=12)
        assert sum(d['count'] for d in days['days']) == mon['count']
        print('days:', len(days['days']), 'count', sum(d['count'] for d in days['days']))
    items, _ = get('media.items', kind='image', dir=folder_path, limit=12)
    assert items['items'] and items['total'] > 0
    print('items:', len(items['items']), '/', items['total'])
    for sort in ('taken_desc', 'taken_asc', 'name_asc', 'size_desc'):
        a, _ = get('media.items', dir=folder_path, sort=sort, limit=4)
        assert len(a['items']) == 4 and a['next'], sort
        b, _ = get('media.items', dir=folder_path, sort=sort, limit=4, cursor=a['next'])
        assert b['items'] and b['items'][0]['path'] not in {x['path'] for x in a['items']}, sort
        print('sort ok:', sort, a['items'][0]['name'], '->', b['items'][0]['name'])
    one, _ = get('media.item', path=items['items'][0]['path'])
    assert one['path'] == items['items'][0]['path']
    for tier in ('tiny', 'card', 'preview'):
        r = s.get(BASE, params={'action': 'files.thumb', 'path': one['path'], 'tier': tier}, timeout=120)
        assert r.status_code == 200 and len(r.content) > 100
        print('thumb', tier, len(r.content), r.headers.get('content-type'))
    videos, _ = get('media.items', kind='video', limit=1)
    if videos['items']:
        v = videos['items'][0]
        r = s.get(BASE, params={'action': 'media.poster', 'path': v['path'], 'v': v['mtime']}, timeout=120)
        assert r.status_code == 200 and r.content[:2] == b'\xff\xd8'
        r2 = s.get(BASE, params={'action': 'media.poster', 'path': v['path'], 'v': v['mtime']},
                   headers={'If-None-Match': r.headers.get('ETag', '')}, timeout=30)
        assert r2.status_code == 304
        print('poster ok:', v['name'], len(r.content), 'duration', v.get('duration'), 'etag304')
    print('OK')

if __name__ == '__main__':
    try:
        main()
    except AssertionError as e:
        print('FAIL:', e)
        sys.exit(1)
