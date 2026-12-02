<?php
/**
 * SQLite-backed media library: indexing, album/timeline queries, pre-generation.
 */
declare(strict_types=1);

require_once __DIR__ . '/media.php';
require_once __DIR__ . '/jobs.php'; // tn_job_new / tn_job_list
require_once __DIR__ . '/files.php'; // tn_safe_path
require_once __DIR__ . '/media_video.php'; // tn_video_ffmpeg (require_once cycle-safe)

function tn_media_db(): ?SQLite3
{
    static $db = null;
    static $tried = false;
    if ($tried) {
        return $db;
    }
    $tried = true;
    $path = tn_media_db_path();
    @mkdir(dirname($path), 0777, true);
    try {
        $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
        $db->busyTimeout(5000);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA synchronous=NORMAL');
        $db->exec('PRAGMA temp_store=MEMORY');
        $db->exec('CREATE TABLE IF NOT EXISTS media (
            path TEXT PRIMARY KEY, share TEXT, dir TEXT, name TEXT, ext TEXT, kind TEXT,
            size INTEGER, mtime INTEGER, width INTEGER, height INTEGER,
            orientation INTEGER DEFAULT 1, taken_at INTEGER, camera TEXT,
            raw INTEGER DEFAULT 0, indexed_at INTEGER, last_seen INTEGER
        )');
        foreach (['taken_ym' => 'INTEGER', 'taken_ymd' => 'INTEGER'] as $col => $type) {
            if (!tn_media_has_column($db, 'media', $col)) {
                $db->exec('ALTER TABLE media ADD COLUMN ' . $col . ' ' . $type);
            }
        }
        $db->exec('CREATE INDEX IF NOT EXISTS media_taken ON media(taken_at DESC, path DESC)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_ym ON media(taken_ym)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_ymd ON media(taken_ymd)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_name ON media(name, path)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_size ON media(size DESC, path)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_dir_taken ON media(dir, taken_at DESC, path DESC)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_ym_dir ON media(taken_ym, dir, kind)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_ymd_dir ON media(taken_ymd, dir)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_dir ON media(dir)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_share ON media(share)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_kind ON media(kind)');
        $db->exec('CREATE TABLE IF NOT EXISTS dirs (
            path TEXT PRIMARY KEY, share TEXT, mtime INTEGER, scanned_at INTEGER,
            files INTEGER, images INTEGER, last_seen INTEGER
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS thumbs (
            path TEXT, tier TEXT, file TEXT, bytes INTEGER, created INTEGER, accessed INTEGER,
            PRIMARY KEY(path,tier)
        )');
        $db->exec('CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT)');
        $db->exec('CREATE TABLE IF NOT EXISTS media_folders (
            path TEXT PRIMARY KEY, parent TEXT NOT NULL, name TEXT NOT NULL, share TEXT NOT NULL,
            depth INTEGER NOT NULL, direct_total INTEGER DEFAULT 0,
            total INTEGER NOT NULL, images INTEGER NOT NULL, raws INTEGER NOT NULL,
            videos INTEGER NOT NULL, bytes INTEGER NOT NULL,
            min_taken INTEGER, max_taken INTEGER,
            cover TEXT, cover_mtime INTEGER, cover_kind TEXT,
            has_children INTEGER DEFAULT 0
        )');
        $db->exec('CREATE INDEX IF NOT EXISTS media_folders_parent ON media_folders(parent)');
        $db->exec('CREATE INDEX IF NOT EXISTS media_folders_share ON media_folders(share)');
        $db->exec('CREATE TABLE IF NOT EXISTS media_video (
            path TEXT PRIMARY KEY, duration REAL, width INTEGER, height INTEGER,
            codec TEXT, probed_at INTEGER, error TEXT
        )');
        return $db;
    } catch (Throwable $e) {
        error_log('[tanknas] media db: ' . $e->getMessage());
        $db = null;
        return null;
    }
}

function tn_media_kv_get(string $key): ?string
{
    $db = tn_media_db();
    if (!$db) return null;
    $stmt = $db->prepare('SELECT v FROM kv WHERE k=:k');
    $stmt->bindValue(':k', $key, SQLITE3_TEXT);
    $res = $stmt->execute();
    $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : null;
    $stmt->close();
    return $row ? (string)$row['v'] : null;
}

function tn_media_kv_set(string $key, string $value): void
{
    $db = tn_media_db();
    if (!$db) return;
    $stmt = $db->prepare('INSERT INTO kv(k,v) VALUES(:k,:v) ON CONFLICT(k) DO UPDATE SET v=excluded.v');
    $stmt->bindValue(':k', $key, SQLITE3_TEXT);
    $stmt->bindValue(':v', $value, SQLITE3_TEXT);
    $stmt->execute();
    $stmt->close();
}

function tn_media_has_column(SQLite3 $db, string $table, string $column): bool
{
    $res = $db->query('PRAGMA table_info(' . $table . ')');
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
        if ((string)$row['name'] === $column) return true;
    }
    return false;
}

function tn_media_backfill_dates(?SQLite3 $db = null): int
{
    $db = $db ?: tn_media_db();
    if (!$db) return 0;
    $res = $db->query('SELECT rowid AS rid, taken_at FROM media WHERE taken_ym IS NULL OR taken_ymd IS NULL');
    $up = $db->prepare('UPDATE media SET taken_ym=:ym, taken_ymd=:ymd WHERE rowid=:rid');
    $n = 0;
    $db->exec('BEGIN IMMEDIATE');
    try {
        while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
            $ts = max(0, (int)$row['taken_at']);
            $up->bindValue(':ym', (int)date('Ym', $ts), SQLITE3_INTEGER);
            $up->bindValue(':ymd', (int)date('Ymd', $ts), SQLITE3_INTEGER);
            $up->bindValue(':rid', (int)$row['rid'], SQLITE3_INTEGER);
            $up->execute();
            $up->reset();
            $n++;
        }
        $up->close();
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        throw $e;
    }
    return $n;
}

/**
 * Build the recursive folder index from media rows. Counts include descendants.
 */
function tn_media_rebuild_folders(?SQLite3 $db = null): array
{
    $db = $db ?: tn_media_db();
    if (!$db) throw new RuntimeException('媒体数据库不可用');
    $db->exec('BEGIN IMMEDIATE');
    try {
        $nodes = [];
        $ensure = function (string $path) use (&$nodes): array {
            if (isset($nodes[$path])) return $nodes[$path];
            $share = '';
            $depth = 0;
            $parent = '/mnt/user';
            if (str_starts_with($path, '/mnt/user/')) {
                $rel = substr($path, strlen('/mnt/user/'));
                $parts = explode('/', $rel);
                $share = $parts[0];
                $depth = count($parts);
                $parent = $depth <= 1 ? '/mnt/user' : '/mnt/user/' . implode('/', array_slice($parts, 0, -1));
            }
            $name = $path === '/mnt/user' ? '全部媒体' : basename($path);
            $node = [
                'path' => $path, 'parent' => $parent, 'name' => $name, 'share' => $share,
                'depth' => $depth, 'direct_total' => 0, 'total' => 0,
                'images' => 0, 'raws' => 0, 'videos' => 0, 'bytes' => 0,
                'min_taken' => null, 'max_taken' => null,
                'cover' => null, 'cover_mtime' => null, 'cover_kind' => null,
                'has_children' => 0,
            ];
            $nodes[$path] = $node;
            return $node;
        };
        // Ensure ancestors exist for every direct directory.
        $res = $db->query('SELECT dir, COUNT(*) total,
            SUM(CASE WHEN kind="image" AND raw=0 THEN 1 ELSE 0 END) images,
            SUM(CASE WHEN kind="image" AND raw=1 THEN 1 ELSE 0 END) raws,
            SUM(CASE WHEN kind="video" THEN 1 ELSE 0 END) videos,
            SUM(size) bytes, MIN(taken_at) min_taken, MAX(taken_at) max_taken
            FROM media GROUP BY dir');
        while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
            $dir = (string)$row['dir'];
            if (!str_starts_with($dir, '/mnt/user/')) continue;
            $ensure($dir);
            $node = &$nodes[$dir];
            $node['direct_total'] = (int)$row['total'];
            $node['total'] = (int)$row['total'];
            $node['images'] = (int)$row['images'];
            $node['raws'] = (int)$row['raws'];
            $node['videos'] = (int)$row['videos'];
            $node['bytes'] = (int)$row['bytes'];
            $node['min_taken'] = $row['min_taken'] !== null ? (int)$row['min_taken'] : null;
            $node['max_taken'] = $row['max_taken'] !== null ? (int)$row['max_taken'] : null;
            unset($node);
            // Build each ancestor up to the share root.
            $rel = substr($dir, strlen('/mnt/user/'));
            $parts = explode('/', $rel);
            $cur = '/mnt/user/' . $parts[0];
            $ensure($cur);
            for ($i = 1; $i < count($parts); $i++) {
                $cur .= '/' . $parts[$i];
                $ensure($cur);
            }
        }
        // Pick a cover for every direct directory (prefer photo, then RAW, then video).
        $covers = [];
        $res = $db->query('SELECT dir,path,kind,raw,taken_at,mtime FROM (
            SELECT dir,path,kind,raw,taken_at,mtime,
              ROW_NUMBER() OVER (PARTITION BY dir ORDER BY
                CASE WHEN kind="image" AND raw=0 THEN 0 WHEN kind="image" THEN 1 ELSE 2 END,
                taken_at DESC, path DESC) rn
            FROM media) WHERE rn=1');
        while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
            $covers[(string)$row['dir']] = [
                'path' => (string)$row['path'],
                'mtime' => (int)$row['mtime'],
                'kind' => (int)$row['raw'] === 1 ? 'raw' : (string)$row['kind'],
                'taken' => (int)$row['taken_at'],
            ];
        }
        foreach ($covers as $dir => $cover) {
            if (!isset($nodes[$dir])) continue;
            $nodes[$dir]['cover'] = $cover['path'];
            $nodes[$dir]['cover_mtime'] = $cover['mtime'];
            $nodes[$dir]['cover_kind'] = $cover['kind'];
        }
        // Aggregate bottom-up: deepest paths first.
        uksort($nodes, fn($a, $b) => substr_count($b, '/') <=> substr_count($a, '/'));
        foreach ($nodes as $path => &$node) {
            $parent = $node['parent'];
            if ($parent === '/mnt/user' || !isset($nodes[$parent])) continue;
            $p = &$nodes[$parent];
            $p['total'] += $node['total'];
            $p['images'] += $node['images'];
            $p['raws'] += $node['raws'];
            $p['videos'] += $node['videos'];
            $p['bytes'] += $node['bytes'];
            $p['has_children'] = 1;
            if ($node['min_taken'] !== null && ($p['min_taken'] === null || $node['min_taken'] < $p['min_taken'])) $p['min_taken'] = $node['min_taken'];
            if ($node['max_taken'] !== null && ($p['max_taken'] === null || $node['max_taken'] > $p['max_taken'])) $p['max_taken'] = $node['max_taken'];
            if ($node['cover'] !== null) {
                $pp = $p['cover_kind'] === 'image' ? 2 : ($p['cover_kind'] === 'raw' ? 1 : ($p['cover_kind'] === 'video' ? 0 : -1));
                $np = $node['cover_kind'] === 'image' ? 2 : ($node['cover_kind'] === 'raw' ? 1 : ($node['cover_kind'] === 'video' ? 0 : -1));
                if ($np > $pp || ($np === $pp && (int)$node['cover_mtime'] > (int)$p['cover_mtime'])) {
                    $p['cover'] = $node['cover'];
                    $p['cover_mtime'] = $node['cover_mtime'];
                    $p['cover_kind'] = $node['cover_kind'];
                }
            }
            unset($p);
        }
        unset($node);
        $db->exec('DELETE FROM media_folders');
        $ins = $db->prepare('INSERT INTO media_folders
            (path,parent,name,share,depth,direct_total,total,images,raws,videos,bytes,min_taken,max_taken,cover,cover_mtime,cover_kind,has_children)
            VALUES (:path,:parent,:name,:share,:depth,:direct_total,:total,:images,:raws,:videos,:bytes,:min_taken,:max_taken,:cover,:cover_mtime,:cover_kind,:has_children)');
        foreach ($nodes as $node) {
            $ins->bindValue(':path', $node['path'], SQLITE3_TEXT);
            $ins->bindValue(':parent', $node['parent'], SQLITE3_TEXT);
            $ins->bindValue(':name', $node['name'], SQLITE3_TEXT);
            $ins->bindValue(':share', $node['share'], SQLITE3_TEXT);
            $ins->bindValue(':depth', $node['depth'], SQLITE3_INTEGER);
            $ins->bindValue(':direct_total', $node['direct_total'], SQLITE3_INTEGER);
            $ins->bindValue(':total', $node['total'], SQLITE3_INTEGER);
            $ins->bindValue(':images', $node['images'], SQLITE3_INTEGER);
            $ins->bindValue(':raws', $node['raws'], SQLITE3_INTEGER);
            $ins->bindValue(':videos', $node['videos'], SQLITE3_INTEGER);
            $ins->bindValue(':bytes', $node['bytes'], SQLITE3_INTEGER);
            $ins->bindValue(':min_taken', $node['min_taken'], $node['min_taken'] !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
            $ins->bindValue(':max_taken', $node['max_taken'], $node['max_taken'] !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
            $ins->bindValue(':cover', $node['cover'], $node['cover'] !== null ? SQLITE3_TEXT : SQLITE3_NULL);
            $ins->bindValue(':cover_mtime', $node['cover_mtime'], $node['cover_mtime'] !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
            $ins->bindValue(':cover_kind', $node['cover_kind'], $node['cover_kind'] !== null ? SQLITE3_TEXT : SQLITE3_NULL);
            $ins->bindValue(':has_children', $node['has_children'], SQLITE3_INTEGER);
            $ins->execute();
            $ins->reset();
        }
        $ins->close();
        $db->exec('COMMIT');
        tn_media_kv_set('folders_built_at', (string)time());
        return ['folders' => count($nodes)];
    } catch (Throwable $e) {
        @$db->exec('ROLLBACK');
        throw $e;
    }
}

function tn_media_ensure_v2(?SQLite3 $db = null): bool
{
    $db = $db ?: tn_media_db();
    if (!$db) return false;
    $ver = (int)(tn_media_kv_get('schema_version') ?? 0);
    $hasMedia = (int)($db->querySingle('SELECT COUNT(*) FROM media') ?? 0);
    if ($ver >= 2) return true;
    $lock = @fopen(TN_TMP . '/locks/media-migrate.lock', 'c');
    if ($lock && !@flock($lock, LOCK_EX | LOCK_NB)) {
        return false;
    }
    try {
        if ($hasMedia > 0) {
            tn_media_backfill_dates($db);
            tn_media_rebuild_folders($db);
        }
        tn_media_kv_set('schema_version', '2');
        return true;
    } finally {
        if ($lock) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }
}

function tn_media_like(string $s): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}

function tn_media_cache_size_mb(): int
{
    @mkdir(TN_TMP . '/cache', 0777, true);
    $cache = TN_TMP . '/cache/media-size.json';
    $c = tn_read_json($cache);
    if (is_array($c) && (time() - (int)($c['ts'] ?? 0)) < 60) {
        return (int)($c['mb'] ?? 0);
    }
    $dir = tn_media_cache_dir();
    if (!is_dir($dir)) return 0;
    [$rc, $out] = tn_cmd(['du', '-sm', $dir], 10);
    $mb = $rc === 0 ? (int)trim($out) : 0;
    tn_write_json($cache, ['ts' => time(), 'mb' => $mb]);
    return $mb;
}

function tn_media_status(): array
{
    $db = tn_media_db();
    $out = [
        'initialized' => false,
        'db' => tn_media_db_path(),
        'cache_mb' => tn_media_cache_size_mb(),
        'images' => 0,
        'raw' => 0,
        'videos' => 0,
        'total' => 0,
        'last_scan' => null,
        'scanning' => null,
        'roots' => (array)(tn_media_cfg()['roots'] ?? ['/mnt/user']),
    ];
    if (!$db) {
        $out['error'] = '媒体数据库不可用（缓存池未挂载？）';
        return $out;
    }
    try {
        $res = $db->query('SELECT
            SUM(CASE WHEN kind="image" AND raw=0 THEN 1 ELSE 0 END) images,
            SUM(CASE WHEN kind="image" AND raw=1 THEN 1 ELSE 0 END) raw,
            SUM(CASE WHEN kind="video" THEN 1 ELSE 0 END) videos,
            COUNT(*) total FROM media');
        $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : null;
        if ($row) {
            $out['images'] = (int)$row['images'];
            $out['raw'] = (int)$row['raw'];
            $out['videos'] = (int)$row['videos'];
            $out['total'] = (int)$row['total'];
        }
        $out['initialized'] = $out['total'] > 0;
        $last = tn_media_kv_get('last_scan');
        if ($last) {
            $out['last_scan'] = json_decode($last, true);
        }
        foreach (tn_job_list(8) as $j) {
            if (($j['type'] ?? '') === 'media_scan' && in_array($j['status'] ?? '', ['queued', 'running'], true)) {
                $out['scanning'] = $j;
                break;
            }
        }
        $out['db_mb'] = is_file($out['db']) ? round(filesize($out['db']) / 1048576, 1) : 0;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    return $out;
}

/** Start (or continue) indexing as a background job. */
function tn_media_start_scan(array $opts = []): array
{
    $cfg = tn_media_cfg();
    $roots = $opts['roots'] ?? ($cfg['roots'] ?? ['/mnt/user']);
    if (!is_array($roots) || !$roots) {
        $roots = ['/mnt/user'];
    }
    $valid = [];
    foreach ($roots as $r) {
        if (!is_string($r) || !str_starts_with($r, '/mnt/user')) {
            continue;
        }
        $real = realpath($r);
        if ($real !== false && is_dir($real)) {
            $valid[] = $real;
        }
    }
    if (!$valid) {
        throw new RuntimeException('没有可扫描的目录');
    }
    $full = !empty($opts['full']);
    $force = !empty($opts['force']);
    $job = tn_job_new('media_scan', $full ? '重建媒体索引' : ($force ? '刷新媒体目录' : '更新媒体索引'), [
        'roots' => array_values(array_unique($valid)),
        'full' => $full,
        'force' => $force,
        'exclude' => (array)($cfg['exclude'] ?? []),
    ]);
    return $job;
}

function tn_media_scan_worker(string $jobId, array $opts, callable $progress, callable $cancelled): array
{
    $db = tn_media_db();
    if (!$db) {
        throw new RuntimeException('媒体数据库不可用');
    }
    @proc_nice(19);
    @shell_exec('ionice -c 3 -p ' . (int)getmypid() . ' 2>/dev/null');
    $lock = @fopen(TN_TMP . '/locks/media-scan.lock', 'c');
    if ($lock && !@flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('已有媒体扫描正在运行');
    }
    $roots = (array)($opts['roots'] ?? ['/mnt/user']);
    $exclude = array_map('strtolower', (array)($opts['exclude'] ?? []));
    $full = !empty($opts['full']);
    $force = !empty($opts['force']);
    $scanId = time();
    $scanned = 0;
    $images = 0;
    $videos = 0;
    $dirs = 0;

    $insert = $db->prepare('INSERT INTO media
        (path,share,dir,name,ext,kind,size,mtime,width,height,orientation,taken_at,taken_ym,taken_ymd,camera,raw,indexed_at,last_seen)
        VALUES (:path,:share,:dir,:name,:ext,:kind,:size,:mtime,:width,:height,:orientation,:taken_at,:taken_ym,:taken_ymd,:camera,:raw,:indexed_at,:last_seen)
        ON CONFLICT(path) DO UPDATE SET
          share=excluded.share, dir=excluded.dir, name=excluded.name, ext=excluded.ext, kind=excluded.kind,
          size=excluded.size, mtime=excluded.mtime, width=excluded.width, height=excluded.height,
          orientation=excluded.orientation, taken_at=excluded.taken_at, taken_ym=excluded.taken_ym,
          taken_ymd=excluded.taken_ymd, camera=excluded.camera, raw=excluded.raw,
          indexed_at=excluded.indexed_at, last_seen=excluded.last_seen');
    $qdir = $db->prepare('SELECT path FROM media WHERE dir=:dir');
    $del = $db->prepare('DELETE FROM media WHERE path=:path');
    $updir = $db->prepare('INSERT INTO dirs(path,share,mtime,scanned_at,files,images,last_seen)
        VALUES(:path,:share,:mtime,:scan,:files,:images,:scan)
        ON CONFLICT(path) DO UPDATE SET mtime=excluded.mtime, scanned_at=excluded.scanned_at, files=excluded.files, images=excluded.images, last_seen=excluded.last_seen');

    $skipNames = array_merge($exclude, ['#recycle', '@eadir', 'system volume information', '$recycle.bin', '.tanknas-media', 'node_modules', '.git']);
    $isMediaExt = static function (string $ext): ?string {
        if (tn_media_is_image_ext($ext)) return 'image';
        if (in_array($ext, ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg'], true)) return 'video';
        return null;
    };

    $scanDir = function (string $dir, string $share, int $depth) use (&$scanDir, &$scanned, &$images, &$videos, &$dirs, $db, $insert, $qdir, $del, $updir, $isMediaExt, $skipNames, $progress, $cancelled, $scanId, $force): void {
        if ($depth > 24 || is_link($dir) || !is_dir($dir)) {
            return;
        }
        $base = strtolower(basename($dir));
        if (in_array($base, $skipNames, true) || str_starts_with($base, '.')) {
            return;
        }
        if (str_starts_with($dir, '/mnt/user/')) {
            $rel = substr($dir, strlen('/mnt/user/'));
            $share = explode('/', $rel)[0];
        }
        $dirMtime = (int)@filemtime($dir);
        $known = $db->prepare('SELECT mtime FROM dirs WHERE path=:p');
        $known->bindValue(':p', $dir, SQLITE3_TEXT);
        $kr = $known->execute();
        $krow = $kr ? $kr->fetchArray(SQLITE3_ASSOC) : null;
        $known->close();
        if (!$force && $krow && (int)$krow['mtime'] === $dirMtime) {
            $touch = $db->prepare('UPDATE dirs SET scanned_at=:scan, last_seen=:scan WHERE path=:p');
            $touch->bindValue(':scan', $scanId, SQLITE3_INTEGER);
            $touch->bindValue(':p', $dir, SQLITE3_TEXT);
            $touch->execute();
            $touch->close();
            return;
        }
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return;
        }
        $dirs++;
        $seen = [];
        $fileCount = 0;
        $imageCount = 0;
        try {
            foreach ($entries as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if ($cancelled()) {
                    throw new RuntimeException('任务已取消');
                }
                $fullPath = rtrim($dir, '/') . '/' . $name;
                if (is_link($fullPath)) {
                    continue;
                }
                if (is_dir($fullPath)) {
                    $scanDir($fullPath, $share, $depth + 1);
                    continue;
                }
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $kind = $isMediaExt($ext);
                if ($kind === null) {
                    continue;
                }
                $st = @lstat($fullPath);
                if (!$st || ($st['mode'] & 0170000) !== 0100000) {
                    continue;
                }
                try {
                    $meta = tn_media_probe_meta($fullPath);
                } catch (Throwable $e) {
                    $meta = ['kind' => $kind, 'width' => null, 'height' => null, 'orientation' => 1, 'taken_at' => null, 'camera' => '', 'raw' => 0];
                }
                $insert->bindValue(':path', $fullPath, SQLITE3_TEXT);
                $insert->bindValue(':share', $share, SQLITE3_TEXT);
                $insert->bindValue(':dir', $dir, SQLITE3_TEXT);
                $insert->bindValue(':name', $name, SQLITE3_TEXT);
                $insert->bindValue(':ext', $ext, SQLITE3_TEXT);
                $insert->bindValue(':kind', $kind, SQLITE3_TEXT);
                $insert->bindValue(':size', (int)$st['size'], SQLITE3_INTEGER);
                $insert->bindValue(':mtime', (int)$st['mtime'], SQLITE3_INTEGER);
                $insert->bindValue(':width', $meta['width'] !== null ? (int)$meta['width'] : null, $meta['width'] !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
                $insert->bindValue(':height', $meta['height'] !== null ? (int)$meta['height'] : null, $meta['height'] !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
                $insert->bindValue(':orientation', (int)($meta['orientation'] ?? 1), SQLITE3_INTEGER);
                $takenAt = (int)($meta['taken_at'] ?? $st['mtime']);
                $insert->bindValue(':taken_at', $takenAt, SQLITE3_INTEGER);
                $insert->bindValue(':taken_ym', (int)date('Ym', max(0, $takenAt)), SQLITE3_INTEGER);
                $insert->bindValue(':taken_ymd', (int)date('Ymd', max(0, $takenAt)), SQLITE3_INTEGER);
                $insert->bindValue(':camera', (string)($meta['camera'] ?? ''), SQLITE3_TEXT);
                $insert->bindValue(':raw', !empty($meta['raw']) ? 1 : 0, SQLITE3_INTEGER);
                $insert->bindValue(':indexed_at', time(), SQLITE3_INTEGER);
                $insert->bindValue(':last_seen', $scanId, SQLITE3_INTEGER);
                $insert->execute();
                $insert->reset();
                $seen[$fullPath] = true;
                $fileCount++;
                if ($kind === 'image') $imageCount++;
                if ($kind === 'video') $videos++;
                if ($kind === 'image') $images++;
                $scanned++;
                if (($scanned % 25) === 0) {
                    $progress($scanned, 0, '索引中 · ' . $name);
                }
                if (($scanned % 200) === 0) {
                    usleep(5000);
                }
            }
            // Remove rows for files removed from this directory (directory mtime changed).
            $qdir->bindValue(':dir', $dir, SQLITE3_TEXT);
            $res = $qdir->execute();
            $existing = [];
            while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
                $existing[] = (string)$row['path'];
            }
            $qdir->reset();
            foreach ($existing as $path) {
                if (!isset($seen[$path])) {
                    $del->bindValue(':path', $path, SQLITE3_TEXT);
                    $del->execute();
                    $del->reset();
                }
            }
            $updir->bindValue(':path', $dir, SQLITE3_TEXT);
            $updir->bindValue(':share', $share, SQLITE3_TEXT);
            $updir->bindValue(':mtime', $dirMtime, SQLITE3_INTEGER);
            $updir->bindValue(':scan', $scanId, SQLITE3_INTEGER);
            $updir->bindValue(':files', $fileCount, SQLITE3_INTEGER);
            $updir->bindValue(':images', $imageCount, SQLITE3_INTEGER);
            $updir->execute();
            $updir->reset();
        } catch (Throwable $e) {
            throw $e;
        }
    };

    $db->exec('BEGIN IMMEDIATE');
    if ($full) {
        // Keep the old index visible to readers until the rebuild commits.
        $db->exec('DELETE FROM media');
        $db->exec('DELETE FROM dirs');
    }
    foreach ($roots as $root) {
        $root = rtrim((string)$root, '/');
        if ($root === '' || !is_dir($root)) {
            continue;
        }
        $share = basename($root);
        if (str_starts_with($root, '/mnt/user/')) {
            $rel = substr($root, strlen('/mnt/user/'));
            $share = explode('/', $rel)[0];
        }
        $scanDir($root, $share, 0);
    }

    $insert->close();
    $qdir->close();
    $del->close();
    $updir->close();
    $db->exec('COMMIT');
    @$db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    @$db->exec('ANALYZE');
    @$db->exec('PRAGMA optimize');
    try {
        tn_media_rebuild_folders($db);
        tn_media_kv_set('schema_version', '2');
    } catch (Throwable $e) {
        error_log('[tanknas] folder rebuild: ' . $e->getMessage());
    }
    if ($lock) {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
    $stats = [
        'ts' => time(),
        'files' => $scanned,
        'images' => $images,
        'videos' => $videos,
        'dirs' => $dirs,
        'roots' => $roots,
        'full' => $full,
    ];
    tn_media_kv_set('last_scan', json_encode($stats, JSON_UNESCAPED_UNICODE));
    try {
        // Warm the album aggregate cache so the first media-page load is fast.
        tn_media_albums();
    } catch (Throwable $e) {
        // non-fatal
    }
    if ($videos > 0 && function_exists('tn_video_ffmpeg') && tn_video_ffmpeg()) {
        try {
            tn_job_new('media_video_probe', '探测视频信息', ['limit' => 10000]);
        } catch (Throwable $e) {
            // non-fatal
        }
    }
    return $stats;
}

function tn_media_folder_node(array $row): array
{
    return [
        'path' => (string)$row['path'],
        'parent' => (string)$row['parent'],
        'name' => (string)$row['name'],
        'share' => (string)$row['share'],
        'depth' => (int)$row['depth'],
        'direct_total' => (int)$row['direct_total'],
        'total' => (int)$row['total'],
        'images' => (int)$row['images'],
        'raws' => (int)$row['raws'],
        'videos' => (int)$row['videos'],
        'bytes' => (int)$row['bytes'],
        'min_taken' => $row['min_taken'] !== null ? (int)$row['min_taken'] : null,
        'max_taken' => $row['max_taken'] !== null ? (int)$row['max_taken'] : null,
        'cover' => $row['cover'] !== null ? (string)$row['cover'] : null,
        'cover_mtime' => $row['cover_mtime'] !== null ? (int)$row['cover_mtime'] : null,
        'cover_kind' => $row['cover_kind'] !== null ? (string)$row['cover_kind'] : null,
        'has_children' => (int)$row['has_children'] === 1,
    ];
}

function tn_media_folder_validate(string $path): string
{
    $path = rtrim(trim($path), '/');
    if ($path === '' || $path === '/mnt/user') return '/mnt/user';
    if (!str_starts_with($path, '/mnt/user/')) {
        throw new RuntimeException('目录不在媒体库范围');
    }
    $safe = tn_safe_path($path);
    if (!str_starts_with($safe, '/mnt/user/') && $safe !== '/mnt/user') {
        throw new RuntimeException('目录不在媒体库范围');
    }
    return $safe;
}

function tn_media_tree(string $parent = '/mnt/user'): array
{
    $db = tn_media_db();
    if (!$db) throw new RuntimeException('媒体数据库不可用');
    tn_media_ensure_v2($db);
    $parent = tn_media_folder_validate($parent);
    $stmt = $db->prepare('SELECT * FROM media_folders WHERE parent=:p ORDER BY name COLLATE NOCASE ASC');
    $stmt->bindValue(':p', $parent, SQLITE3_TEXT);
    $res = $stmt->execute();
    $nodes = [];
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
        $nodes[] = tn_media_folder_node($row);
    }
    $stmt->close();
    $total = 0;
    if ($parent === '/mnt/user') {
        $total = (int)($db->querySingle('SELECT COALESCE(SUM(total),0) FROM media_folders WHERE parent="/mnt/user"') ?? 0);
    } else {
        $row = $db->querySingle('SELECT total FROM media_folders WHERE path=' . "'" . SQLite3::escapeString($parent) . "'", true);
        $total = is_array($row) ? (int)$row['total'] : 0;
    }
    return ['parent' => $parent, 'total' => $total, 'nodes' => $nodes];
}

function tn_media_breadcrumb(string $path): array
{
    $db = tn_media_db();
    if (!$db) throw new RuntimeException('媒体数据库不可用');
    tn_media_ensure_v2($db);
    $path = tn_media_folder_validate($path);
    $out = [['path' => '/mnt/user', 'name' => '全部媒体', 'total' => (int)($db->querySingle('SELECT COALESCE(SUM(total),0) FROM media_folders WHERE parent="/mnt/user"') ?? 0)]];
    if ($path === '/mnt/user') return $out;
    $parts = explode('/', trim(substr($path, strlen('/mnt/user/')), '/'));
    $cur = '/mnt/user';
    foreach ($parts as $part) {
        $cur .= '/' . $part;
        $stmt = $db->prepare('SELECT path,name,total FROM media_folders WHERE path=:p');
        $stmt->bindValue(':p', $cur, SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
        $stmt->close();
        $out[] = ['path' => $cur, 'name' => $row ? (string)$row['name'] : $part, 'total' => $row ? (int)$row['total'] : 0];
    }
    return $out;
}

function tn_media_folder(string $path): array
{
    $db = tn_media_db();
    if (!$db) throw new RuntimeException('媒体数据库不可用');
    tn_media_ensure_v2($db);
    $path = tn_media_folder_validate($path);
    if ($path === '/mnt/user') {
        return ['path' => '/mnt/user', 'name' => '全部媒体', 'total' => (int)($db->querySingle('SELECT COALESCE(SUM(total),0) FROM media_folders WHERE parent="/mnt/user"') ?? 0)];
    }
    $stmt = $db->prepare('SELECT * FROM media_folders WHERE path=:p');
    $stmt->bindValue(':p', $path, SQLITE3_TEXT);
    $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
    $stmt->close();
    if (!$row) throw new RuntimeException('文件夹不在媒体索引中');
    return tn_media_folder_node($row);
}

function tn_media_facets(array $p): array
{
    $db = tn_media_db();
    if (!$db) throw new RuntimeException('媒体数据库不可用');
    tn_media_ensure_v2($db);
    $where = [];
    $bind = [];
    $share = trim((string)($p['share'] ?? ''));
    if ($share !== '') { $where[] = 'share=:share'; $bind[':share'] = [$share, SQLITE3_TEXT]; }
    $dir = trim((string)($p['dir'] ?? ''));
    if ($dir !== '' && str_starts_with($dir, '/mnt/user')) {
        $dir = rtrim($dir, '/');
        $where[] = "(dir=:dir OR dir LIKE :dirsub ESCAPE '\')";
        $bind[':dir'] = [$dir, SQLITE3_TEXT];
        $bind[':dirsub'] = [tn_media_like($dir) . '/%', SQLITE3_TEXT];
    }
    $kind = (string)($p['kind'] ?? 'all');
    if ($kind === 'image') $where[] = 'kind="image" AND raw=0';
    elseif ($kind === 'raw') $where[] = 'kind="image" AND raw=1';
    elseif ($kind === 'video') $where[] = 'kind="video"';
    $q = trim((string)($p['q'] ?? ''));
    if ($q !== '') { $where[] = "name LIKE :q ESCAPE '\'"; $bind[':q'] = ['%' . tn_media_like($q) . '%', SQLITE3_TEXT]; }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $yy = (int)($p['year'] ?? 0);
    $mm = (int)($p['month'] ?? 0);
    $key = sha1(json_encode([$whereSql, $bind, $yy, $mm, tn_media_kv_get('last_scan') ?? '']));
    $cache = TN_TMP . '/cache/facets-' . $key . '.json';
    $c = tn_read_json($cache);
    if (is_array($c) && (time() - (int)($c['ts'] ?? 0)) < 60) return $c['data'];

    $stmt = $db->prepare('SELECT taken_ym AS ym, COUNT(*) c FROM media ' . $whereSql . ' GROUP BY taken_ym ORDER BY taken_ym DESC');
    foreach ($bind as $k => [$v, $t]) $stmt->bindValue($k, $v, $t);
    $res = $stmt->execute();
    $months = [];
    $years = [];
    $total = 0;
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
        $ym = (int)$row['ym'];
        if ($ym <= 0) continue;
        $y = intdiv($ym, 100);
        $m = $ym % 100;
        $c = (int)$row['c'];
        $months[] = ['year' => $y, 'month' => $m, 'key' => $ym, 'count' => $c];
        $years[$y] = ($years[$y] ?? 0) + $c;
        $total += $c;
    }
    $stmt->close();
    $yearList = [];
    foreach ($years as $y => $c) $yearList[] = ['year' => $y, 'count' => $c];
    usort($yearList, fn($a, $b) => $b['year'] <=> $a['year']);
    $days = [];
    if ($yy > 0 && $mm > 0) {
        $start = (int)($yy . sprintf('%02d', $mm) . '00');
        $end = $start + 99;
        $where2 = $where;
        $bind2 = $bind;
        $where2[] = 'taken_ymd >= :d1 AND taken_ymd <= :d2';
        $bind2[':d1'] = [$start, SQLITE3_INTEGER];
        $bind2[':d2'] = [$end, SQLITE3_INTEGER];
        $sql2 = 'SELECT taken_ymd AS ymd, COUNT(*) c FROM media WHERE ' . implode(' AND ', $where2) . ' GROUP BY taken_ymd ORDER BY taken_ymd ASC';
        $st2 = $db->prepare($sql2);
        foreach ($bind2 as $k => [$v, $t]) $st2->bindValue($k, $v, $t);
        $r2 = $st2->execute();
        while ($r2 && ($row = $r2->fetchArray(SQLITE3_ASSOC))) {
            $days[] = ['date' => (int)$row['ymd'], 'count' => (int)$row['c']];
        }
        $st2->close();
    }
    $data = ['total' => $total, 'years' => $yearList, 'months' => $months, 'days' => $days];
    tn_write_json($cache, ['ts' => time(), 'data' => $data]);
    return $data;
}

function tn_media_query_items(array $p): array
{
    $db = tn_media_db();
    if (!$db) {
        throw new RuntimeException('媒体数据库不可用');
    }
    tn_media_ensure_v2($db);
    $where = [];
    $bind = [];
    $kind = (string)($p['kind'] ?? 'all');
    if ($kind === 'image') $where[] = 'kind="image" AND raw=0';
    elseif ($kind === 'raw') $where[] = 'kind="image" AND raw=1';
    elseif ($kind === 'video') $where[] = 'kind="video"';
    $share = trim((string)($p['share'] ?? ''));
    if ($share !== '') {
        $where[] = 'share=:share';
        $bind[':share'] = [$share, SQLITE3_TEXT];
    }
    $dir = trim((string)($p['dir'] ?? ''));
    if ($dir !== '' && str_starts_with($dir, '/mnt/user')) {
        $dir = rtrim($dir, '/');
        $where[] = "(dir=:dir OR dir LIKE :dirsub ESCAPE '\\')";
        $bind[':dir'] = [$dir, SQLITE3_TEXT];
        $bind[':dirsub'] = [tn_media_like($dir) . '/%', SQLITE3_TEXT];
    }
    $q = trim((string)($p['q'] ?? ''));
    if ($q !== '') {
        $where[] = "name LIKE :q ESCAPE '\\'";
        $bind[':q'] = ['%' . tn_media_like($q) . '%', SQLITE3_TEXT];
    }
    $from = (int)($p['from'] ?? 0);
    $to = (int)($p['to'] ?? 0);
    if ($from > 0) {
        $where[] = 'taken_at >= :from';
        $bind[':from'] = [$from, SQLITE3_INTEGER];
    }
    if ($to > 0) {
        $where[] = 'taken_at <= :to';
        $bind[':to'] = [$to, SQLITE3_INTEGER];
    }
    $limit = max(1, min(200, (int)($p['limit'] ?? 120)));
    $sort = (string)($p['sort'] ?? 'taken_desc');
    $sortDef = [
        'taken_desc' => ['field' => 'taken_at', 'order' => 'taken_at DESC, path DESC', 'op' => '<', 'type' => SQLITE3_INTEGER],
        'taken_asc' => ['field' => 'taken_at', 'order' => 'taken_at ASC, path ASC', 'op' => '>', 'type' => SQLITE3_INTEGER],
        'name_asc' => ['field' => 'name', 'order' => 'name ASC, path ASC', 'op' => '>', 'type' => SQLITE3_TEXT],
        'size_desc' => ['field' => 'size', 'order' => 'size DESC, path DESC', 'op' => '<', 'type' => SQLITE3_INTEGER],
    ];
    if (!isset($sortDef[$sort])) { $sort = 'taken_desc'; }
    $sd = $sortDef[$sort];

    $countWhere = $where;
    $countBind = $bind;
    $cursor = (string)($p['cursor'] ?? '');
    if ($cursor !== '') {
        $raw = json_decode(base64_decode($cursor) ?: '', true);
        if (is_array($raw) && count($raw) >= 2) {
            $cv = $raw[0];
            $cp = (string)$raw[1];
            if ($sort === 'name_asc') {
                $where[] = '(name > :cv OR (name = :cv AND path > :cp))';
                $cv = (string)$cv;
            } else {
                $where[] = '(' . $sd['field'] . ' ' . $sd['op'] . ' :cv OR (' . $sd['field'] . ' = :cv AND path ' . $sd['op'] . ' :cp))';
                $cv = (int)$cv;
            }
            $bind[':cv'] = [$cv, $sd['type']];
            $bind[':cp'] = [$cp, SQLITE3_TEXT];
        }
    }
    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $countSql = 'SELECT COUNT(*) c FROM media ' . ($countWhere ? ('WHERE ' . implode(' AND ', $countWhere)) : '');
    @mkdir(TN_TMP . '/cache', 0777, true);
    $countKey = TN_TMP . '/cache/count-' . sha1($countSql . json_encode($countBind) . (tn_media_kv_get('last_scan') ?? '')) . '.json';
    $cc = tn_read_json($countKey);
    if (is_array($cc) && (time() - (int)($cc['ts'] ?? 0)) < 30) {
        $total = (int)($cc['total'] ?? 0);
    } else {
        $cs = $db->prepare($countSql);
        foreach ($countBind as $k => [$v, $t]) $cs->bindValue($k, $v, $t);
        $cr = $cs->execute();
        $crow = $cr ? $cr->fetchArray(SQLITE3_ASSOC) : null;
        $total = $crow ? (int)($crow['c'] ?? 0) : 0;
        $cs->close();
        tn_write_json($countKey, ['ts' => time(), 'total' => $total]);
    }

    $sql = 'SELECT path,share,dir,name,ext,kind,size,mtime,width,height,orientation,taken_at,camera,raw,
        (SELECT duration FROM media_video v WHERE v.path=media.path) duration
        FROM media ' . $whereSql . ' ORDER BY ' . $sd['order'] . ' LIMIT :lim';
    $stmt = $db->prepare($sql);
    foreach ($bind as $k => [$v, $t]) $stmt->bindValue($k, $v, $t);
    $stmt->bindValue(':lim', $limit + 1, SQLITE3_INTEGER);
    $res = $stmt->execute();
    $items = [];
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
        $items[] = [
            'path' => (string)$row['path'],
            'share' => (string)$row['share'],
            'dir' => (string)$row['dir'],
            'name' => (string)$row['name'],
            'ext' => (string)$row['ext'],
            'kind' => (string)$row['kind'],
            'raw' => (int)$row['raw'] === 1,
            'size' => (int)$row['size'],
            'mtime' => (int)$row['mtime'],
            'width' => $row['width'] !== null ? (int)$row['width'] : null,
            'height' => $row['height'] !== null ? (int)$row['height'] : null,
            'orientation' => (int)$row['orientation'],
            'taken_at' => (int)$row['taken_at'],
            'camera' => (string)$row['camera'],
            'duration' => $row['duration'] !== null ? (float)$row['duration'] : null,
        ];
    }
    $stmt->close();
    $hasMore = count($items) > $limit;
    if ($hasMore) array_pop($items);
    $next = null;
    if ($hasMore && $items) {
        $last = end($items);
        $val = $last[$sd['field']] ?? ($sd['field'] === 'taken_at' ? $last['taken_at'] : $last['name']);
        $next = base64_encode(json_encode([$val, $last['path']], JSON_UNESCAPED_UNICODE));
    }
    return [
        'items' => $items,
        'total' => $total,
        'has_more' => $hasMore,
        'next' => $next,
        'limit' => $limit,
        'sort' => $sort,
    ];
}

function tn_media_albums(): array
{
    $db = tn_media_db();
    if (!$db) {
        throw new RuntimeException('媒体数据库不可用');
    }
    @mkdir(TN_TMP . '/cache', 0777, true);
    $cacheFile = TN_TMP . '/cache/media-albums.json';
    $stamp = tn_media_kv_get('last_scan') ?: '';
    $cached = tn_read_json($cacheFile);
    if (is_array($cached) && ($cached['stamp'] ?? '') === $stamp && (time() - (int)($cached['ts'] ?? 0)) < 300) {
        return $cached['data'];
    }
    $shares = [];
    $res = $db->query("SELECT share, COUNT(*) c, SUM(CASE WHEN kind='video' THEN 1 ELSE 0 END) v, MIN(path) cover
        FROM media GROUP BY share ORDER BY c DESC");
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
        $shares[] = [
            'name' => (string)$row['share'],
            'count' => (int)$row['c'],
            'videos' => (int)$row['v'],
            'cover' => (string)$row['cover'],
        ];
    }
    $dirs = [];
    $res = $db->query("SELECT share, dir, COUNT(*) c, SUM(CASE WHEN kind='video' THEN 1 ELSE 0 END) v, MIN(path) cover
        FROM media GROUP BY share, dir ORDER BY c DESC LIMIT 4000");
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) {
        $share = (string)$row['share'];
        $d = (string)$row['dir'];
        $rel = $d;
        $prefix = '/mnt/user/' . $share;
        if (str_starts_with($rel, $prefix)) {
            $rel = ltrim(substr($rel, strlen($prefix)), '/');
        }
        $top = $rel === '' ? '' : explode('/', $rel)[0];
        $key = $share . '|' . $top;
        if (!isset($dirs[$key])) {
            $dirs[$key] = [
                'share' => $share,
                'name' => $top === '' ? '（根目录）' : $top,
                'path' => $top === '' ? $prefix : $prefix . '/' . $top,
                'count' => 0,
                'videos' => 0,
                'cover' => (string)$row['cover'],
            ];
        }
        $dirs[$key]['count'] += (int)$row['c'];
        $dirs[$key]['videos'] += (int)$row['v'];
    }
    usort($dirs, fn($a, $b) => $b['count'] <=> $a['count']);
    $data = ['shares' => $shares, 'dirs' => array_slice(array_values($dirs), 0, 300)];
    tn_write_json($cacheFile, ['stamp' => $stamp, 'ts' => time(), 'data' => $data]);
    return $data;
}

function tn_media_item(string $path): ?array
{
    $db = tn_media_db();
    if (!$db) return null;
    $stmt = $db->prepare('SELECT * FROM media WHERE path=:p');
    $stmt->bindValue(':p', $path, SQLITE3_TEXT);
    $res = $stmt->execute();
    $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : null;
    $stmt->close();
    if (!$row) return null;
    $out = [
        'path' => (string)$row['path'], 'share' => (string)$row['share'], 'dir' => (string)$row['dir'],
        'name' => (string)$row['name'], 'ext' => (string)$row['ext'], 'kind' => (string)$row['kind'],
        'raw' => (int)$row['raw'] === 1, 'size' => (int)$row['size'], 'mtime' => (int)$row['mtime'],
        'width' => $row['width'] !== null ? (int)$row['width'] : null,
        'height' => $row['height'] !== null ? (int)$row['height'] : null,
        'orientation' => (int)$row['orientation'], 'taken_at' => (int)$row['taken_at'],
        'camera' => (string)$row['camera'],
    ];
    $neighbor = function (string $op, string $order) use ($db, $row): ?string {
        $sql = 'SELECT path FROM media WHERE (taken_at ' . $op . ' :t OR (taken_at = :t AND path ' . $op . ' :p))
            ORDER BY taken_at ' . $order . ', path ' . $order . ' LIMIT 1';
        $st = $db->prepare($sql);
        $st->bindValue(':t', (int)$row['taken_at'], SQLITE3_INTEGER);
        $st->bindValue(':p', (string)$row['path'], SQLITE3_TEXT);
        $r = $st->execute();
        $v = $r ? $r->fetchArray(SQLITE3_ASSOC) : null;
        $st->close();
        return $v ? (string)$v['path'] : null;
    };
    $out['prev'] = $neighbor('>', 'ASC');
    $out['next'] = $neighbor('<', 'DESC');
    return $out;
}

function tn_media_pregen_worker(string $jobId, array $opts, callable $progress, callable $cancelled): array
{
    $db = tn_media_db();
    if (!$db) throw new RuntimeException('媒体数据库不可用');
    @proc_nice(19);
    $dir = (string)($opts['dir'] ?? '');
    if ($dir === '' || !str_starts_with($dir, '/mnt/user')) {
        throw new RuntimeException('目录非法');
    }
    $tier = tn_media_normalize_tier((string)($opts['tier'] ?? 'card'));
    $limit = max(1, min(5000, (int)($opts['limit'] ?? 500)));
    $full = !empty($opts['full']);
    if ($full) {
        // 全库预生成（填满 SSD 缓存）：遍历所有媒体，缓存命中自动跳过。
        $res = $db->query('SELECT path FROM media ORDER BY dir, taken_at DESC');
        $stmt = null;
    } else {
        $stmt = $db->prepare('SELECT path FROM media WHERE dir=:d OR dir LIKE :sub ESCAPE \'\\\' ORDER BY taken_at DESC LIMIT :lim');
        $stmt->bindValue(':d', rtrim($dir, '/'), SQLITE3_TEXT);
        $stmt->bindValue(':sub', tn_media_like(rtrim($dir, '/')) . '/%', SQLITE3_TEXT);
        $stmt->bindValue(':lim', $limit, SQLITE3_INTEGER);
        $res = $stmt->execute();
    }
    $paths = [];
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) $paths[] = (string)$row['path'];
    if ($stmt) $stmt->close();
    if ($full) {
        // 全库填充只处理图片/RAW（EXIF/内嵌预览，无需 ffmpeg）；视频封面按需生成，
        // 避免个别坏视频抽帧导致 worker 崩溃、整批预生成中断。
        $videoExt = ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg'];
        $paths = array_values(array_filter($paths, fn($p) => !in_array(strtolower(pathinfo($p, PATHINFO_EXTENSION)), $videoExt, true)));
    }
    $done = 0;
    foreach ($paths as $p) {
        if ($cancelled()) throw new RuntimeException('任务已取消');
        $slot = tn_media_slot(30);
        if ($slot === null) throw new RuntimeException('缩略图生成繁忙');
        try {
            tn_media_generate($p, $tier);
        } finally {
            tn_media_slot_release($slot);
        }
        $done++;
        $progress($done, count($paths), '生成缩略图 · ' . basename($p));
    }
    return ['generated' => $done, 'tier' => $tier];
}
