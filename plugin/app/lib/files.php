<?php
/** File Station: safe paths, listing, streaming, previews, edits, uploads, jobs helpers. */
declare(strict_types=1);

require_once __DIR__ . '/exif.php';

function tn_roots(): array
{
    static $roots = null;
    if ($roots !== null) {
        return $roots;
    }
    $defs = [
        ['path' => '/mnt/user', 'label' => '用户共享', 'writable' => true, 'icon' => 'folder'],
        ['path' => '/mnt/cache', 'label' => '缓存池', 'writable' => true, 'icon' => 'hard-drive'],
        ['path' => '/mnt/camera', 'label' => '摄像头（500G 池）', 'writable' => true, 'icon' => 'video'],
        ['path' => '/mnt/disk1', 'label' => '磁盘 1', 'writable' => true, 'icon' => 'hard-drive'],
        ['path' => '/mnt/disk2', 'label' => '磁盘 2', 'writable' => true, 'icon' => 'hard-drive'],
        ['path' => '/boot', 'label' => '闪存（只读）', 'writable' => false, 'icon' => 'usb'],
        ['path' => '/var/log', 'label' => '系统日志（只读）', 'writable' => false, 'icon' => 'file-text'],
    ];
    $roots = [];
    foreach ($defs as $d) {
        $exists = is_dir($d['path']);
        $roots[] = $d + [
            'exists' => $exists,
            'free' => $exists ? (int)@disk_free_space($d['path']) : 0,
            'total' => $exists ? (int)@disk_total_space($d['path']) : 0,
        ];
    }
    return $roots;
}

function tn_root_for(string $path): ?array
{
    $match = null;
    foreach (tn_roots() as $r) {
        $p = $r['path'];
        if ($path === $p || str_starts_with($path, $p . '/')) {
            if ($match === null || strlen($p) > strlen($match['path'])) {
                $match = $r;
            }
        }
    }
    return $match;
}

function tn_norm_path(string $input): string
{
    if ($input === '' || $input[0] !== '/') {
        throw new RuntimeException('路径必须是绝对路径');
    }
    if (str_contains($input, "\0")) {
        throw new RuntimeException('路径包含非法字符');
    }
    $p = preg_replace('#/+#', '/', $input) ?? $input;
    if ($p !== '/') {
        $p = rtrim($p, '/');
    }
    return $p;
}

/**
 * Resolve a user supplied path and make sure it stays inside an allowed root.
 * Missing final components are allowed only when $allowMissing is true (upload/mkdir targets).
 */
function tn_safe_path(string $input, bool $write = false, bool $allowMissing = false): string
{
    $p = tn_norm_path($input);
    if (file_exists($p) || is_link($p)) {
        $real = realpath($p);
        if ($real === false) {
            throw new RuntimeException('无法解析路径');
        }
    } else {
        if (!$allowMissing) {
            throw new RuntimeException('路径不存在');
        }
        $parent = realpath(dirname($p));
        if ($parent === false) {
            throw new RuntimeException('父目录不存在');
        }
        $real = rtrim($parent, '/') . '/' . basename($p);
    }
    $root = tn_root_for($real);
    if ($root === null) {
        throw new RuntimeException('路径不在允许的范围内');
    }
    if ($write) {
        if (empty($root['writable']) || str_starts_with($real, '/boot')) {
            throw new RuntimeException('该位置为只读');
        }
    }
    return $real;
}

/** Resolve the parent of an entry (rename/delete), keeping the final component un-followed. */
function tn_safe_entry(string $input, bool $write = true): string
{
    $p = tn_norm_path($input);
    $base = basename($p);
    if ($base === '' || $base === '.' || $base === '..') {
        throw new RuntimeException('路径非法');
    }
    $parent = realpath(dirname($p));
    if ($parent === false) {
        throw new RuntimeException('父目录不存在');
    }
    $full = rtrim($parent, '/') . '/' . $base;
    $root = tn_root_for($full);
    if ($root === null) {
        throw new RuntimeException('路径不在允许的范围内');
    }
    if ($write && (empty($root['writable']) || str_starts_with($full, '/boot'))) {
        throw new RuntimeException('该位置为只读');
    }
    return $full;
}

function tn_mode_string(int $mode): string
{
    $out = '';
    $flags = [0x100, 0x80, 0x40, 0x20, 0x10, 0x8, 0x4, 0x2, 0x1];
    $chars = ['r', 'w', 'x', 'r', 'w', 'x', 'r', 'w', 'x'];
    foreach ($flags as $i => $bit) {
        $out .= ($mode & $bit) ? $chars[$i] : '-';
    }
    return $out;
}

function tn_entry(string $dir, string $name): array
{
    $full = $dir . '/' . $name;
    $st = @lstat($full);
    $isLink = is_link($full);
    $isDir = is_dir($full);
    $isFile = is_file($full);
    $size = null;
    $type = 'other';
    if ($isLink) {
        $type = 'link';
    } elseif ($isDir) {
        $type = 'dir';
    } elseif ($isFile) {
        $type = 'file';
    }
    if ($isFile && !$isLink) {
        $size = (int)@filesize($full);
    }
    $ext = '';
    if (!$isDir) {
        $pos = strrpos($name, '.');
        if ($pos !== false && $pos < strlen($name) - 1) {
            $ext = strtolower(substr($name, $pos + 1));
        }
    }
    return [
        'name' => $name,
        'path' => $full,
        'type' => $type,
        'is_dir' => $isDir,
        'size' => $size,
        'mtime' => $st ? (int)$st['mtime'] : 0,
        'mode' => $st ? tn_mode_string($st['mode']) : '',
        'uid' => $st ? (int)$st['uid'] : 0,
        'gid' => $st ? (int)$st['gid'] : 0,
        'hidden' => str_starts_with($name, '.'),
        'ext' => $ext,
        'link_target' => $isLink ? (string)@readlink($full) : null,
        'broken' => $isLink ? (!file_exists($full) && !is_dir($full)) : false,
    ];
}

function tn_dir_cache_dir(): string
{
    $preferred = '/mnt/cache/.tanknas-media/cache/dircache';
    if (is_dir('/mnt/cache') && is_writable('/mnt/cache')) {
        @mkdir($preferred, 0777, true);
        if (is_dir($preferred) && is_writable($preferred)) return $preferred;
    }
    $fallback = TN_TMP . '/dircache';
    @mkdir($fallback, 0777, true);
    return $fallback;
}

function tn_list_dir(string $path, bool $showHidden = false, int $limit = 200, int $offset = 0, string $type = 'all'): array
{
    $dir = tn_safe_path($path);
    if (!is_dir($dir)) {
        throw new RuntimeException('不是目录');
    }
    $root = tn_root_for($dir);
    $writable = $root !== null && !empty($root['writable']) && is_writable($dir) && !str_starts_with($dir, '/boot');
    $limit = max(1, min(1000, $limit));
    $offset = max(0, $offset);

    // Directory listing cache: stat-heavy scans are reused for a few seconds.
    // Directory mtime covers add/remove/rename; file content edits invalidate
    // thumbnails via their own mtime-keyed URLs.
    $cacheDir = tn_dir_cache_dir();
    $cacheFile = $cacheDir . '/' . sha1($dir) . '.json';
    $dirMtime = (int)@filemtime($dir);
    $cache = tn_read_json($cacheFile);
    if (!is_array($cache) || (int)($cache['mtime'] ?? -1) !== $dirMtime || (time() - (int)($cache['created'] ?? 0)) > 600) {
        $all = [];
        $truncated = false;
        $dh = @opendir($dir);
        if ($dh === false) {
            throw new RuntimeException('目录不可读');
        }
        while (($name = readdir($dh)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $all[] = tn_entry($dir, $name);
            if (count($all) >= 10000) {
                $truncated = true;
                break;
            }
        }
        closedir($dh);
        usort($all, function ($a, $b) {
            if ($a['is_dir'] !== $b['is_dir']) {
                return $a['is_dir'] ? -1 : 1;
            }
            return strnatcasecmp($a['name'], $b['name']);
        });
        $cache = ['created' => time(), 'mtime' => $dirMtime, 'entries' => $all, 'truncated' => $truncated];
        tn_write_json($cacheFile, $cache);
    }

    $items = $cache['entries'] ?? [];
    if (!$showHidden) {
        $items = array_values(array_filter($items, fn($e) => empty($e['hidden'])));
    }
    if ($type === 'image') {
        $items = array_values(array_filter($items, fn($e) => $e['is_dir'] || in_array(strtolower((string)$e['ext']), ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'avif', 'heic', 'heif', 'nef', 'cr2', 'cr3', 'arw', 'dng', 'orf', 'rw2', 'raf', 'srw'], true)));
    } elseif ($type === 'video') {
        $items = array_values(array_filter($items, fn($e) => $e['is_dir'] || in_array(strtolower((string)$e['ext']), ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg'], true)));
    }
    $total = count($items);
    $page = array_slice($items, $offset, $limit);
    return [
        'path' => $dir,
        'parent' => ($root !== null && $dir !== $root['path']) ? dirname($dir) : null,
        'root' => $root['path'] ?? null,
        'writable' => $writable,
        'free' => (int)@disk_free_space($dir),
        'total_size' => 0,
        'capacity' => (int)@disk_total_space($dir),
        'items' => $page,
        'total' => $total,
        'offset' => $offset,
        'limit' => $limit,
        'has_more' => ($offset + count($page)) < $total,
        'truncated' => (bool)($cache['truncated'] ?? false),
    ];
}

function tn_stat_path(string $path): array
{
    $p = tn_safe_path($path);
    $e = tn_entry(dirname($p), basename($p));
    $e['root'] = tn_root_for($p)['path'] ?? null;
    $e['mime'] = is_file($p) ? (tn_mime($p) ?? '') : '';
    $e['realpath'] = realpath($p) ?: $p;
    return $e;
}

function tn_mime(string $path): ?string
{
    if (!is_file($path)) {
        return null;
    }
    $fi = @finfo_open(FILEINFO_MIME_TYPE);
    if ($fi === false) {
        return null;
    }
    $mime = @finfo_file($fi, $path) ?: null;
    finfo_close($fi);
    return $mime;
}

function tn_unique_name(string $dir, string $name): string
{
    $target = $dir . '/' . $name;
    if (!file_exists($target) && !is_link($target)) {
        return $name;
    }
    $dot = strrpos($name, '.');
    $base = $dot !== false && $dot > 0 ? substr($name, 0, $dot) : $name;
    $ext = $dot !== false && $dot > 0 ? substr($name, $dot) : '';
    for ($i = 1; $i < 1000; $i++) {
        $candidate = $base . ' (' . $i . ')' . $ext;
        if (!file_exists($dir . '/' . $candidate) && !is_link($dir . '/' . $candidate)) {
            return $candidate;
        }
    }
    return $base . '-' . bin2hex(random_bytes(3)) . $ext;
}

function tn_mkdir(string $parent, string $name): array
{
    $dir = tn_safe_path($parent, true);
    if (!is_dir($dir)) {
        throw new RuntimeException('父路径不是目录');
    }
    $name = tn_safe_name($name);
    $target = $dir . '/' . $name;
    if (file_exists($target) || is_link($target)) {
        throw new RuntimeException('同名文件或目录已存在');
    }
    if (!@mkdir($target, 0777)) {
        throw new RuntimeException('创建目录失败');
    }
    @chmod($target, 0777);
    tn_default_owner($target);
    tn_audit('files.mkdir', ['path' => $target]);
    return ['path' => $target];
}

function tn_rename(string $path, string $newName): array
{
    $src = tn_safe_entry($path, true);
    $dir = dirname($src);
    $newName = tn_safe_name($newName);
    $dst = $dir . '/' . $newName;
    if ($dst === $src) {
        return ['path' => $src];
    }
    if (file_exists($dst) || is_link($dst)) {
        throw new RuntimeException('目标名称已存在');
    }
    if (!@rename($src, $dst)) {
        throw new RuntimeException('重命名失败');
    }
    tn_audit('files.rename', ['from' => $src, 'to' => $dst]);
    return ['path' => $dst];
}

function tn_fs_count(array $paths): int
{
    $count = 0;
    $walk = function (string $p) use (&$walk, &$count): void {
        $st = @lstat($p);
        if ($st === false) {
            return;
        }
        $count++;
        if (is_link($p) || !is_dir($p)) {
            return;
        }
        $dh = @opendir($p);
        if ($dh === false) {
            return;
        }
        while (($n = readdir($dh)) !== false) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $walk($p . '/' . $n);
        }
        closedir($dh);
    };
    foreach ($paths as $p) {
        $walk($p);
    }
    return $count;
}

function tn_fs_delete(array $paths, ?callable $progress = null, ?callable $cancelled = null): int
{
    $total = tn_fs_count($paths);
    $done = 0;
    $tick = function (string $current) use (&$done, $total, $progress): void {
        $done++;
        if ($progress) {
            $progress($done, $total, $current);
        }
    };
    $remove = function (string $p) use (&$remove, $tick, $cancelled): void {
        if ($cancelled && $cancelled()) {
            throw new RuntimeException('任务已取消');
        }
        $st = @lstat($p);
        if ($st === false) {
            return;
        }
        if (is_link($p) || !is_dir($p)) {
            if (!@unlink($p)) {
                throw new RuntimeException('无法删除: ' . $p);
            }
            $tick($p);
            return;
        }
        $dh = @opendir($p);
        if ($dh === false) {
            throw new RuntimeException('无法读取目录: ' . $p);
        }
        while (($n = readdir($dh)) !== false) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $remove(rtrim($p, '/') . '/' . $n);
        }
        closedir($dh);
        if (!@rmdir($p)) {
            throw new RuntimeException('无法删除目录: ' . $p);
        }
        $tick($p);
    };
    foreach ($paths as $p) {
        $remove($p);
    }
    return $done;
}

function tn_fs_copy_pairs(array $pairs, bool $move, ?callable $progress = null, ?callable $cancelled = null): int
{
    $total = 0;
    foreach ($pairs as $pair) {
        $total += tn_fs_count([$pair[0]]);
    }
    $done = 0;
    $tick = function (string $current) use (&$done, $total, $progress): void {
        $done++;
        if ($progress) {
            $progress($done, $total, $current);
        }
    };
    $copy = function (string $src, string $dst) use (&$copy, $tick, $cancelled): void {
        if ($cancelled && $cancelled()) {
            throw new RuntimeException('任务已取消');
        }
        $st = @lstat($src);
        if ($st === false) {
            return;
        }
        if (is_link($src)) {
            $target = (string)@readlink($src);
            @symlink($target, $dst);
            $tick($src);
            return;
        }
        if (is_dir($src)) {
            if (!is_dir($dst) && !@mkdir($dst, 0777, true)) {
                throw new RuntimeException('无法创建目录: ' . $dst);
            }
            @chmod($dst, $st['mode'] & 0777);
            tn_default_owner($dst);
            $dh = @opendir($src);
            if ($dh === false) {
                throw new RuntimeException('无法读取目录: ' . $src);
            }
            while (($n = readdir($dh)) !== false) {
                if ($n === '.' || $n === '..') {
                    continue;
                }
                $copy(rtrim($src, '/') . '/' . $n, rtrim($dst, '/') . '/' . $n);
            }
            closedir($dh);
            @touch($dst, (int)$st['mtime']);
            return;
        }
        if (!@copy($src, $dst)) {
            throw new RuntimeException('复制失败: ' . $src);
        }
        @chmod($dst, $st['mode'] & 0777);
        @touch($dst, (int)$st['mtime']);
        tn_default_owner($dst);
        $tick($src);
    };

    foreach ($pairs as $pair) {
        [$src, $dst] = $pair;
        if (is_dir($src) && !is_link($src) && ($dst === $src || str_starts_with($dst, rtrim($src, '/') . '/'))) {
            throw new RuntimeException('不能复制/移动到自身内部: ' . basename($src));
        }
        if (!file_exists($src) && !is_link($src)) {
            throw new RuntimeException('源路径不存在: ' . $src);
        }
        if (file_exists($dst) || is_link($dst)) {
            throw new RuntimeException('目标已存在: ' . $dst);
        }
        if ($move) {
            if (@rename($src, $dst)) {
                $n = tn_fs_count([$dst]);
                $done += $n;
                if ($progress) {
                    $progress($done, $total, $dst);
                }
                continue;
            }
        }
        $copy($src, $dst);
        if ($move) {
            tn_fs_delete([$src]);
        }
    }
    return $done;
}

function tn_zip_dir(): string
{
    $preferred = '/mnt/cache/.tanknas-media/zips';
    if (is_dir('/mnt/cache') && is_writable('/mnt/cache')) {
        @mkdir($preferred, 0777, true);
        if (is_dir($preferred) && is_writable($preferred)) return $preferred;
    }
    $fallback = TN_TMP . '/zips';
    @mkdir($fallback, 0777, true);
    return $fallback;
}

function tn_zip_is_fallback(string $dir): bool
{
    return str_starts_with($dir, TN_TMP . '/');
}

function tn_zip_path(string $id): string
{
    return tn_zip_dir() . '/' . $id . '.zip';
}

function tn_zip_store_ext(string $path): bool
{
    static $compressed = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'heif',
        'nef', 'cr2', 'cr3', 'arw', 'dng', 'orf', 'rw2', 'raf', 'srw',
        'mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg',
        'mp3', 'flac', 'aac', 'm4a', 'ogg', 'opus', 'wma', 'ape',
        'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst',
    ];
    return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $compressed, true);
}

/** Remove descendants when a parent path is already selected. */
function tn_fs_prune_paths(array $paths): array
{
    $paths = array_values(array_unique(array_filter($paths, 'is_string')));
    usort($paths, fn($a, $b) => strlen($a) <=> strlen($b));
    $out = [];
    foreach ($paths as $p) {
        $covered = false;
        foreach ($out as $parent) {
            if ($p === $parent || str_starts_with($p, rtrim($parent, '/') . '/')) { $covered = true; break; }
        }
        if (!$covered) $out[] = $p;
    }
    return $out;
}

function tn_fs_stats(array $paths): array
{
    $count = 0;
    $bytes = 0;
    $walk = function (string $p) use (&$walk, &$count, &$bytes): void {
        $st = @lstat($p);
        if ($st === false) return;
        $count++;
        if (!is_dir($p) || is_link($p)) { $bytes += (int)($st['size'] ?? 0); return; }
        $dh = @opendir($p);
        if ($dh === false) return;
        while (($n = readdir($dh)) !== false) {
            if ($n === '.' || $n === '..') continue;
            $walk(rtrim($p, '/') . '/' . $n);
        }
        closedir($dh);
    };
    foreach ($paths as $p) $walk($p);
    return ['count' => $count, 'bytes' => $bytes];
}

/**
 * Cheap content fingerprint for zip dedup: entry-level lstat (size+mtime) of each
 * selected path. O(#paths), keeps dedup instant. A directory's mtime catches
 * direct child add/remove/rename; deep in-place edits are not detected (documented
 * limitation — use force=1 to repack). Camera dedup uses segment count+bytes instead.
 */
function tn_fs_fingerprint(array $paths): string
{
    $items = [];
    foreach ($paths as $p) {
        $st = @lstat($p);
        $items[] = [$p, $st ? (int)$st['size'] : 0, $st ? (int)$st['mtime'] : 0];
    }
    return sha1((string)json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function tn_fs_zip(array $paths, string $dest, ?callable $progress = null, ?callable $cancelled = null, string $mode = 'store'): int
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP zip 扩展不可用');
    }
    @set_time_limit(0);
    $paths = tn_fs_prune_paths($paths);
    if (!$paths) throw new RuntimeException('没有可压缩的文件');
    $stats = tn_fs_stats($paths);
    $total = max(1, (int)$stats['count']);
    $totalBytes = (int)$stats['bytes'];
    $dir = dirname($dest);
    @mkdir($dir, 0777, true);
    if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('ZIP 目录不可写');
    if (tn_zip_is_fallback($dir) && $totalBytes > 2 * 1024 * 1024 * 1024) {
        throw new RuntimeException('缓存池不可用，回退模式单包限制 2 GB');
    }
    if ($totalBytes > 50 * 1024 * 1024 * 1024) {
        throw new RuntimeException('单次打包不能超过 50 GB');
    }
    $free = @disk_free_space($dir);
    if ($free !== false && $totalBytes > ((int)$free - 1024 * 1024 * 1024)) {
        throw new RuntimeException('目标磁盘空间不足（需要约 ' . round($totalBytes / 1073741824, 1) . ' GB）');
    }
    $done = 0;
    $bytesDone = 0;
    $zip = new ZipArchive();
    if ($zip->open($dest, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('无法创建压缩包');
    }
    $setMode = function (string $local, string $path) use ($zip, $mode): void {
        if ($mode === 'store' || ($mode !== 'auto' && $mode !== 'deflate' && true)) {
            $zip->setCompressionName($local, ZipArchive::CM_STORE);
        } elseif ($mode === 'auto' && tn_zip_store_ext($path)) {
            $zip->setCompressionName($local, ZipArchive::CM_STORE);
        }
    };
    $add = function (string $path, string $local) use (&$add, &$done, &$bytesDone, $zip, $total, $totalBytes, $progress, $cancelled, $setMode): void {
        if ($cancelled && $cancelled()) {
            $zip->close();
            @unlink($dest);
            throw new RuntimeException('任务已取消');
        }
        $st = @lstat($path);
        if ($st === false) return;
        if (is_link($path)) {
            $zip->addFromString($local, (string)@readlink($path));
            $zip->setCompressionName($local, ZipArchive::CM_STORE);
            $done++;
        } elseif (is_dir($path)) {
            $zip->addEmptyDir($local);
            $done++;
            $dh = @opendir($path);
            if ($dh !== false) {
                while (($n = readdir($dh)) !== false) {
                    if ($n === '.' || $n === '..') continue;
                    $add(rtrim($path, '/') . '/' . $n, rtrim($local, '/') . '/' . $n);
                }
                closedir($dh);
            }
        } else {
            $zip->addFile($path, $local);
            $setMode($local, $path);
            $done++;
            $bytesDone += (int)($st['size'] ?? 0);
        }
        if ($progress) {
            $pct = $totalBytes > 0 ? min(99, (int)floor($bytesDone / $totalBytes * 100)) : min(99, (int)floor($done / $total * 100));
            $progress($done, $total, $local, $pct);
        }
    };
    $used = [];
    foreach ($paths as $p) {
        $base = basename($p);
        if (isset($used[$base])) $base = $base . '-' . substr(sha1($p), 0, 6);
        $used[$base] = true;
        $add($p, $base);
    }
    if (!$zip->close()) {
        @unlink($dest);
        throw new RuntimeException('压缩失败');
    }
    return $done;
}

function tn_fs_unzip(string $archive, string $dest, ?callable $progress = null, ?callable $cancelled = null): int
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP zip 扩展不可用');
    }
    $zip = new ZipArchive();
    if ($zip->open($archive) !== true) {
        throw new RuntimeException('无法打开压缩包（仅支持 zip）');
    }
    $total = $zip->numFiles;
    for ($i = 0; $i < $total; $i++) {
        $name = (string)$zip->getNameIndex($i);
        $norm = str_replace('\\', '/', $name);
        if (str_starts_with($norm, '/') || preg_match('#(^|/)\.\.(/|$)#', $norm)) {
            $zip->close();
            throw new RuntimeException('压缩包包含不安全路径: ' . $name);
        }
    }
    if (!is_dir($dest) && !@mkdir($dest, 0777, true)) {
        $zip->close();
        throw new RuntimeException('无法创建解压目录');
    }
    for ($i = 0; $i < $total; $i++) {
        if ($cancelled && $cancelled()) {
            $zip->close();
            throw new RuntimeException('任务已取消');
        }
        $name = (string)$zip->getNameIndex($i);
        if (str_ends_with($name, '/')) {
            @mkdir($dest . '/' . rtrim($name, '/'), 0777, true);
        } else {
            $zip->extractTo($dest, $name);
            tn_default_owner($dest . '/' . $name);
        }
        if ($progress) {
            $progress($i + 1, $total, $name);
        }
    }
    $zip->close();
    return $total;
}

function tn_du(string $path): int
{
    [$rc, $out] = tn_cmd(['du', '-sx', '--block-size=1', $path], 300);
    if ($rc === 0 && preg_match('/^(\d+)/', trim($out), $m)) {
        return (int)$m[1];
    }
    return 0;
}

function tn_free_ok(string $dir, int $size): bool
{
    $free = @disk_free_space($dir);
    return $free === false || $free > ($size + 64 * 1024 * 1024);
}

/* -------------------- uploads -------------------- */

function tn_upload_meta_path(string $id): string
{
    return TN_TMP . '/uploads/' . $id . '.json';
}

/** Atomic locked read-modify-write of upload meta (concurrent chunk posts). */
function tn_upload_meta_update(string $id, callable $mutator): ?array
{
    $fp = @fopen(tn_upload_meta_path($id), 'c+');
    if ($fp === false) {
        return null;
    }
    $result = null;
    $written = false;
    try {
        if (!@flock($fp, LOCK_EX)) {
            return null;
        }
        $raw = stream_get_contents($fp);
        $meta = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($meta)) {
            $meta = [];
        }
        $result = $mutator($meta);
        $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json !== false) {
            ftruncate($fp, 0);
            rewind($fp);
            if (fwrite($fp, $json) !== false) {
                fflush($fp);
                $written = true;
            }
        }
    } catch (Throwable $e) {
        error_log('[tanknas upload] meta: ' . $e->getMessage());
    } finally {
        @flock($fp, LOCK_UN);
        fclose($fp);
    }
    return $written ? $result : null;
}

/** Merge [start,end) into a sorted, coalesced range list. */
function tn_upload_merge_range(array $ranges, int $start, int $end): array
{
    $ranges[] = [$start, $end];
    usort($ranges, fn($a, $b) => $a[0] <=> $b[0]);
    $out = [];
    foreach ($ranges as $r) {
        $n = count($out);
        if ($n > 0 && $r[0] <= $out[$n - 1][1]) {
            $out[$n - 1][1] = max($out[$n - 1][1], $r[1]);
        } else {
            $out[] = [$r[0], $r[1]];
        }
    }
    return $out;
}

/** End of the contiguous covered prefix starting at 0. */
function tn_upload_contiguous(array $ranges): int
{
    $end = 0;
    foreach ($ranges as $r) {
        if ($r[0] <= $end) {
            $end = max($end, $r[1]);
        } else {
            break;
        }
    }
    return $end;
}

function tn_upload_get(string $id): array
{
    if (!preg_match('/^[a-f0-9]{24}$/', $id)) {
        throw new RuntimeException('上传标识非法');
    }
    $meta = tn_read_json_shared(tn_upload_meta_path($id));
    if (!is_array($meta) || empty($meta['tempdir'])) {
        throw new RuntimeException('上传会话不存在或已过期');
    }
    return $meta;
}

function tn_upload_cleanup(string $id): void
{
    $meta = tn_read_json(tn_upload_meta_path($id));
    if (is_array($meta) && !empty($meta['tempdir']) && str_starts_with($meta['tempdir'], '/mnt/')) {
        @array_map('unlink', glob($meta['tempdir'] . '/*') ?: []);
        @rmdir($meta['tempdir']);
    }
    @unlink(tn_upload_meta_path($id));
}

function tn_upload_start(string $dir, string $name, int $size, int $mtime, string $conflict): array
{
    $targetDir = tn_safe_path($dir, true);
    if (!is_dir($targetDir)) {
        throw new RuntimeException('目标目录不存在');
    }
    $name = tn_safe_name($name);
    $target = $targetDir . '/' . $name;
    $skip = false;
    if (file_exists($target) || is_link($target)) {
        switch ($conflict) {
            case 'overwrite':
                break;
            case 'skip':
                $skip = true;
                break;
            default:
                $name = tn_unique_name($targetDir, $name);
                $target = $targetDir . '/' . $name;
                break;
        }
    }
    if ($skip) {
        return ['skip' => true, 'target' => $target];
    }
    if ($size > 0 && !tn_free_ok($targetDir, $size)) {
        throw new RuntimeException('目标磁盘空间不足');
    }
    // Remove abandoned chunk uploads older than 24h in the target directory.
    foreach (@glob($targetDir . '/.tn-upload-*', GLOB_ONLYDIR) ?: [] as $old) {
        if (@filemtime($old) < time() - 86400) {
            tn_cmd(['rm', '-rf', '--', $old], 10);
        }
    }
    $id = bin2hex(random_bytes(12));
    $tmp = $targetDir . '/.tn-upload-' . $id;
    if (!@mkdir($tmp, 0700)) {
        throw new RuntimeException('无法创建上传临时目录');
    }
    tn_default_owner($tmp);
    $meta = [
        'id' => $id,
        'target' => $target,
        'tempdir' => $tmp,
        'name' => $name,
        'size' => $size,
        'mtime' => $mtime,
        'received' => 0,
        'ranges' => [],
        'created' => time(),
        'user' => tn_user() ?? 'root',
    ];
    tn_write_json(tn_upload_meta_path($id), $meta);
    @file_put_contents($tmp . '/data', '');
    tn_audit('files.upload.start', ['target' => $target, 'size' => $size]);
    return ['upload_id' => $id, 'target' => $target, 'name' => $name, 'received' => 0, 'skip' => false, 'chunk_size' => tn_chunk_size()];
}

function tn_upload_chunk(string $id): array
{
    $meta = tn_upload_get($id);
    if (!isset($_FILES['chunk']) || !is_array($_FILES['chunk'])) {
        throw new RuntimeException('缺少分片数据');
    }
    $f = $_FILES['chunk'];
    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('分片上传失败 (错误码 ' . ($f['error'] ?? '?') . ')');
    }
    $tmpName = (string)$f['tmp_name'];
    $chunkSize = (int)($f['size'] ?? 0);
    $offset = isset($_POST['offset']) ? (int)$_POST['offset'] : -1;
    if ($offset < 0 || ($offset + $chunkSize) > (int)$meta['size']) {
        throw new RuntimeException('分片偏移量非法');
    }
    $in = @fopen($tmpName, 'rb');
    if (!$in) {
        throw new RuntimeException('无法读取分片');
    }
    $out = @fopen($meta['tempdir'] . '/data', 'c+b');
    if (!$out) {
        fclose($in);
        throw new RuntimeException('无法写入目标文件');
    }
    @flock($out, LOCK_EX);
    fseek($out, $offset);
    $copied = stream_copy_to_stream($in, $out);
    fflush($out);
    @flock($out, LOCK_UN);
    fclose($in);
    fclose($out);
    if ($copied === false || $copied !== $chunkSize) {
        throw new RuntimeException('写入分片失败');
    }
    clearstatcache(true, $meta['tempdir'] . '/data');
    $updated = tn_upload_meta_update($id, function (array &$m) use ($offset, $chunkSize) {
        $ranges = is_array($m['ranges'] ?? null) ? $m['ranges'] : [];
        $ranges = tn_upload_merge_range($ranges, $offset, $offset + $chunkSize);
        $m['ranges'] = $ranges;
        $m['received'] = tn_upload_contiguous($ranges);
        return $m;
    });
    $received = is_array($updated) ? (int)($updated['received'] ?? 0) : max((int)($meta['received'] ?? 0), $offset + $chunkSize);
    return ['received' => $received, 'size' => (int)$meta['size']];
}

function tn_upload_status(string $id): array
{
    $meta = tn_upload_get($id);
    $data = $meta['tempdir'] . '/data';
    $ranges = is_array($meta['ranges'] ?? null) ? $meta['ranges'] : null;
    $received = $ranges !== null
        ? tn_upload_contiguous($ranges)
        : (is_file($data) ? (int)filesize($data) : (int)($meta['received'] ?? 0));
    return [
        'upload_id' => $id,
        'target' => $meta['target'],
        'name' => $meta['name'],
        'size' => (int)$meta['size'],
        'received' => $received,
    ];
}

function tn_upload_finish(string $id): array
{
    $meta = tn_upload_get($id);
    $data = $meta['tempdir'] . '/data';
    $received = (int)@filesize($data);
    if ($received !== (int)$meta['size']) {
        throw new RuntimeException('上传未完成（' . $received . '/' . $meta['size'] . ' 字节）');
    }
    $ranges = is_array($meta['ranges'] ?? null) ? $meta['ranges'] : null;
    if ($ranges !== null && tn_upload_contiguous($ranges) !== (int)$meta['size']) {
        throw new RuntimeException('上传分片不完整，请重试');
    }
    if (file_exists($meta['target'])) {
        // overwrite policy was decided at start, re-confirm it is still a file
        if (is_dir($meta['target'])) {
            throw new RuntimeException('目标是一个目录');
        }
        @unlink($meta['target']);
    }
    if (!@rename($data, $meta['target'])) {
        throw new RuntimeException('无法移动到目标位置');
    }
    @chmod($meta['target'], 0666);
    tn_default_owner($meta['target']);
    if (!empty($meta['mtime'])) {
        @touch($meta['target'], (int)$meta['mtime']);
    }
    @unlink($meta['tempdir'] . '/data');
    @rmdir($meta['tempdir']);
    @unlink(tn_upload_meta_path($id));
    tn_audit('files.upload.finish', ['target' => $meta['target'], 'size' => $received]);
    return ['path' => $meta['target'], 'size' => $received, 'name' => basename($meta['target'])];
}

/* -------------------- streaming / previews -------------------- */

function tn_output_file(string $file, string $downloadName, bool $attachment): void
{
    if (!is_file($file)) {
        http_response_code(404);
        exit;
    }
    @set_time_limit(0);
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    $size = (int)@filesize($file);
    $mime = tn_mime($file) ?: 'application/octet-stream';
    // Fail-closed inline whitelist: only known-safe media/text render inline.
    // Everything else (html/svg/xml/js/unknown) is forced to download, preventing
    // stored XSS via user-uploaded files served in the NAS origin (files.raw etc).
    if (!$attachment) {
        $inlineSafe = (str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml')
            || str_starts_with($mime, 'video/')
            || str_starts_with($mime, 'audio/')
            || $mime === 'application/pdf'
            || $mime === 'text/plain';
        if (!$inlineSafe) {
            $attachment = true;
        }
    }
    $encoded = rawurlencode($downloadName);
    $fallback = preg_replace('/[^\x20-\x7E]/', '_', $downloadName) ?: 'file';
    $disposition = ($attachment ? 'attachment' : 'inline') . '; filename="' . addcslashes($fallback, '"\\') . '"; filename*=UTF-8\'\'' . $encoded;

    $start = 0;
    $end = $size > 0 ? $size - 1 : 0;
    $length = $size;
    $range = (string)($_SERVER['HTTP_RANGE'] ?? '');
    $partial = false;
    if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) && $size > 0) {
        if ($m[1] === '' && $m[2] !== '') {
            $suffix = (int)$m[2];
            $start = max(0, $size - $suffix);
        } else {
            $start = (int)$m[1];
            if ($m[2] !== '') {
                $end = min($size - 1, (int)$m[2]);
            }
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $partial = true;
        $length = $end - $start + 1;
    }

    http_response_code($partial ? 206 : 200);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $length);
    header('Accept-Ranges: bytes');
    header('Content-Disposition: ' . $disposition);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=0, no-cache');
    if ($partial) {
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        exit;
    }
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        http_response_code(500);
        exit;
    }
    if ($start > 0) {
        fseek($fh, $start);
    }
    $left = $length;
    while ($left > 0 && !feof($fh)) {
        $buf = fread($fh, (int)min(262144, $left));
        if ($buf === false || $buf === '') {
            break;
        }
        echo $buf;
        $left -= strlen($buf);
        @flush();
    }
    fclose($fh);
    exit;
}

function tn_stream_path(string $path, bool $attachment): void
{
    $p = tn_safe_path($path);
    if (!is_file($p)) {
        throw new RuntimeException('不是文件');
    }
    tn_output_file($p, basename($p), $attachment);
}

function tn_preview(string $path): array
{
    $p = tn_safe_path($path);
    if (!is_file($p)) {
        throw new RuntimeException('不是文件');
    }
    $size = (int)@filesize($p);
    $name = basename($p);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $mime = tn_mime($p) ?: '';
    $base = ['name' => $name, 'path' => $p, 'size' => $size, 'mime' => $mime, 'ext' => $ext];

    $imageExt = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'avif', 'heic', 'heif'];
    $videoExt = ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg'];
    $audioExt = ['mp3', 'flac', 'wav', 'aac', 'm4a', 'ogg', 'opus', 'wma', 'ape'];
    $textExt = ['txt', 'md', 'log', 'ini', 'cfg', 'conf', 'json', 'xml', 'csv', 'tsv', 'php', 'js', 'mjs', 'css', 'html', 'htm', 'yml', 'yaml', 'sh', 'bash', 'py', 'c', 'h', 'cpp', 'go', 'rs', 'sql', 'toml', 'nfo', 'srt', 'ass', 'vtt', 'env', 'gitignore'];
    $archiveExt = ['zip', 'tar', 'gz', 'tgz', 'bz2', 'tbz', 'xz', 'txz'];

    if ($ext === 'svg') {
        $s = (string)@file_get_contents($p, false, null, 0, 524288);
        return $base + ['kind' => 'text', 'content' => $s, 'encoding' => 'utf-8', 'truncated' => $size > 524288];
    }
    if (tn_exif_is_raw($ext)) {
        $probe = tn_exif_probe($p);
        return $base + [
            'kind' => 'raw',
            'width' => $probe['width'] ?? null,
            'height' => $probe['height'] ?? null,
            'orientation' => $probe['orientation'] ?? 1,
            'preview' => (int)($probe['preview_length'] ?? 0) > 0,
        ];
    }
    if (in_array($ext, $imageExt, true) || str_starts_with($mime, 'image/')) {
        $dims = in_array($ext, ['jpg', 'jpeg'], true)
            ? tn_exif_jpeg_dims($p)
            : (in_array($ext, ['png', 'gif', 'bmp'], true) ? tn_exif_raster_dims($p) : @getimagesize($p));
        return $base + ['kind' => 'image', 'width' => $dims[0] ?? null, 'height' => $dims[1] ?? null];
    }
    if (in_array($ext, $videoExt, true) || str_starts_with($mime, 'video/')) {
        return $base + ['kind' => 'video'];
    }
    if (in_array($ext, $audioExt, true) || str_starts_with($mime, 'audio/')) {
        return $base + ['kind' => 'audio'];
    }
    if ($ext === 'pdf' || $mime === 'application/pdf') {
        return $base + ['kind' => 'pdf'];
    }
    if (in_array($ext, $archiveExt, true)) {
        $entries = [];
        if ($ext === 'zip' && class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($p) === true) {
                $n = min(400, $zip->numFiles);
                for ($i = 0; $i < $n; $i++) {
                    $stat = $zip->statIndex($i);
                    $entries[] = ['name' => (string)($stat['name'] ?? ''), 'size' => (int)($stat['size'] ?? 0)];
                }
                $zip->close();
            }
        } elseif (in_array($ext, ['tar', 'gz', 'tgz', 'bz2', 'tbz', 'xz', 'txz'], true)) {
            [$rc, $out] = tn_cmd(['tar', '-tf', $p], 20);
            if ($rc === 0) {
                foreach (array_slice(explode("\n", trim($out)), 0, 400) as $line) {
                    if ($line !== '') {
                        $entries[] = ['name' => $line, 'size' => null];
                    }
                }
            }
        }
        return $base + ['kind' => 'archive', 'entries' => $entries, 'entry_count' => count($entries)];
    }

    $looksText = in_array($ext, $textExt, true) || str_starts_with($mime, 'text/') || in_array($mime, ['application/json', 'application/xml', 'application/javascript'], true);
    if ($looksText || ($size < 2 * 1024 * 1024 && $mime === '')) {
        $limit = 512 * 1024;
        $s = (string)@file_get_contents($p, false, null, 0, $limit + 1);
        $truncated = strlen($s) > $limit;
        $s = substr($s, 0, $limit);
        if (str_contains(substr($s, 0, 8192), "\0")) {
            return $base + ['kind' => 'binary'];
        }
        $enc = mb_detect_encoding($s, ['UTF-8', 'GB18030', 'BIG-5', 'ISO-8859-1'], true) ?: 'UTF-8';
        if ($enc !== 'UTF-8') {
            $s = mb_convert_encoding($s, 'UTF-8', $enc);
        } elseif (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
        }
        return $base + ['kind' => 'text', 'content' => $s, 'encoding' => $enc, 'truncated' => $truncated];
    }
    return $base + ['kind' => 'binary'];
}

function tn_search_files(string $path, string $query, int $limit = 300): array
{
    $root = tn_safe_path($path);
    if (!is_dir($root)) {
        throw new RuntimeException('不是目录');
    }
    $q = trim($query);
    if ($q === '') {
        throw new RuntimeException('请输入搜索关键词');
    }
    $qLower = mb_strtolower($q);
    $limit = max(1, min(1000, $limit));
    $deadline = microtime(true) + 15;
    $results = [];
    $truncated = false;
    $walk = function (string $dir, int $depth) use (&$walk, &$results, &$truncated, $qLower, $limit, $deadline): void {
        if (count($results) >= $limit || microtime(true) > $deadline || $depth > 8) {
            $truncated = true;
            return;
        }
        $dh = @opendir($dir);
        if ($dh === false) {
            return;
        }
        while (($n = readdir($dh)) !== false) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            if (count($results) >= $limit || microtime(true) > $deadline) {
                $truncated = true;
                break;
            }
            $full = rtrim($dir, '/') . '/' . $n;
            if (is_link($full)) {
                continue;
            }
            if (mb_stripos($n, $qLower) !== false) {
                $results[] = tn_entry($dir, $n);
            }
            if (is_dir($full) && $depth < 8) {
                $walk($full, $depth + 1);
            }
        }
        closedir($dh);
    };
    $walk($root, 0);
    return ['path' => $root, 'query' => $q, 'items' => $results, 'truncated' => $truncated, 'count' => count($results)];
}
