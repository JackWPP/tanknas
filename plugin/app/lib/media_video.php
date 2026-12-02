<?php
/**
 * Video metadata and poster frames. Uses a static ffmpeg copied to
 * /usr/local/sbin by start.sh (the flash filesystem is not executable).
 */
declare(strict_types=1);

require_once __DIR__ . '/media.php';
require_once __DIR__ . '/files.php'; // tn_safe_path
require_once __DIR__ . '/media_index.php'; // tn_media_db (require_once cycle-safe: function-only files)

function tn_video_ffmpeg(): ?string
{
    foreach (['/usr/local/sbin/ffmpeg', '/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg'] as $p) {
        if (is_file($p) && is_executable($p)) return $p;
    }
    return null;
}

function tn_video_is_ext(string $ext): bool
{
    return in_array(strtolower($ext), ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg'], true);
}

function tn_video_exec(array $argv, int $timeout = 45): array
{
    $nice = is_executable('/usr/bin/nice') ? ['/usr/bin/nice', '-n', '19'] : [];
    $io = is_executable('/usr/bin/ionice') ? ['/usr/bin/ionice', '-c', '3'] : [];
    return tn_cmd(array_merge($nice, $io, $argv), $timeout);
}

function tn_video_meta(string $path, bool $force = false): array
{
    $db = tn_media_db();
    $out = ['duration' => null, 'width' => null, 'height' => null, 'codec' => null, 'error' => null];
    if (!$db) { $out['error'] = 'db'; return $out; }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (!tn_video_is_ext($ext) || !is_file($path)) { $out['error'] = 'not_video'; return $out; }
    if (!$force) {
        $st = $db->prepare('SELECT duration,width,height,codec,error,probed_at FROM media_video WHERE path=:p');
        $st->bindValue(':p', $path, SQLITE3_TEXT);
        $row = $st->execute()->fetchArray(SQLITE3_ASSOC);
        $st->close();
        if ($row && (int)($row['probed_at'] ?? 0) !== 0) {
            // Keep previous errors for an hour so broken files don't block pages.
            if (!$row['error'] || (time() - (int)($row['probed_at'] ?? 0)) < 3600) {
                return [
                    'duration' => $row['duration'] !== null ? (float)$row['duration'] : null,
                    'width' => $row['width'] !== null ? (int)$row['width'] : null,
                    'height' => $row['height'] !== null ? (int)$row['height'] : null,
                    'codec' => $row['codec'] !== null ? (string)$row['codec'] : null,
                    'error' => $row['error'] !== null ? (string)$row['error'] : null,
                ];
            }
        }
    }
    $ff = tn_video_ffmpeg();
    if (!$ff) { $out['error'] = 'ffmpeg_missing'; return $out; }
    [$rc, $text] = tn_video_exec([$ff, '-hide_banner', '-i', $path], 45);
    $duration = null;
    if (preg_match('/Duration:\s*(\d+):(\d+):(\d+(?:\.\d+)?)/', $text, $m)) {
        $duration = ((int)$m[1]) * 3600 + ((int)$m[2]) * 60 + (float)$m[3];
    }
    $width = null; $height = null; $codec = null;
    if (preg_match('/Video:\s*([^,\s]+).*?(\d{2,5})x(\d{2,5})/', $text, $m)) {
        $codec = $m[1];
        $width = (int)$m[2];
        $height = (int)$m[3];
    } elseif (preg_match('/(\d{2,5})x(\d{2,5})/', $text, $m)) {
        $width = (int)$m[1];
        $height = (int)$m[2];
    }
    $error = ($duration === null && $width === null) ? 'probe_failed' : null;
    $up = $db->prepare('INSERT INTO media_video(path,duration,width,height,codec,probed_at,error)
        VALUES(:p,:d,:w,:h,:c,:t,:e)
        ON CONFLICT(path) DO UPDATE SET duration=excluded.duration,width=excluded.width,height=excluded.height,codec=excluded.codec,probed_at=excluded.probed_at,error=excluded.error');
    $up->bindValue(':p', $path, SQLITE3_TEXT);
    $up->bindValue(':d', $duration, $duration !== null ? SQLITE3_FLOAT : SQLITE3_NULL);
    $up->bindValue(':w', $width, $width !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
    $up->bindValue(':h', $height, $height !== null ? SQLITE3_INTEGER : SQLITE3_NULL);
    $up->bindValue(':c', $codec, $codec !== null ? SQLITE3_TEXT : SQLITE3_NULL);
    $up->bindValue(':t', time(), SQLITE3_INTEGER);
    $up->bindValue(':e', $error, $error !== null ? SQLITE3_TEXT : SQLITE3_NULL);
    $up->execute();
    $up->close();
    return ['duration' => $duration, 'width' => $width, 'height' => $height, 'codec' => $codec, 'error' => $error];
}

function tn_video_poster_base(string $path): string
{
    $dir = tn_media_cache_dir() . '/posters';
    @mkdir($dir, 0777, true);
    $hash = sha1($path);
    $mtime = (int)@filemtime($path);
    return $dir . '/' . $hash . '-' . $mtime;
}

function tn_video_poster_generate(string $path, string $base): ?string
{
    $ff = tn_video_ffmpeg();
    if (!$ff) return null;
    $meta = tn_video_meta($path);
    $duration = $meta['duration'] !== null ? max(0.0, (float)$meta['duration']) : 0.0;
    $seek = $duration > 3 ? min(1.0, $duration * 0.1) : 0.0;
    $dest = $base . '.jpg';
    foreach (array_values(array_unique([$seek, 0.0])) as $at) {
        $tmp = $dest . '.tmp.' . bin2hex(random_bytes(4)) . '.jpg';
        [$rc] = tn_media_exec_image([
            $ff, '-hide_banner', '-loglevel', 'error', '-ss', number_format($at, 3, '.', ''),
            '-i', $path, '-frames:v', '1', '-vf', 'scale=640:-2', '-q:v', '3', '-y', $tmp,
        ], 60);
        if ($rc === 0 && is_file($tmp) && filesize($tmp) > 0) {
            if (@rename($tmp, $dest)) return $dest;
        }
        @unlink($tmp);
    }
    return null;
}

function tn_video_poster_serve(string $path): void
{
    $p = tn_safe_path($path);
    if (!is_file($p)) { http_response_code(404); exit; }
    $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
    if (!tn_video_is_ext($ext)) { http_response_code(404); exit; }
    if (!tn_video_ffmpeg()) { http_response_code(404); exit; }
    $mtime = (int)@filemtime($p);
    $base = tn_video_poster_base($p);
    $etag = '"' . sha1($p . '|' . $mtime . '|poster') . '"';
    header('Cache-Control: public, max-age=31536000, immutable');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('ETag: ' . $etag);
    if (is_file($base . '.jpg') && (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag)) {
        http_response_code(304);
        exit;
    }
    $file = $base . '.jpg';
    if (!is_file($file)) {
        $slot = tn_media_slot(20);
        if ($slot === null) { http_response_code(503); header('Retry-After: 2'); exit; }
        try {
            $lock = @fopen($base . '.lock', 'c');
            if ($lock) @flock($lock, LOCK_EX);
            if (!is_file($file)) $file = tn_video_poster_generate($p, $base) ?: '';
            if ($lock) { @flock($lock, LOCK_UN); fclose($lock); }
        } finally {
            tn_media_slot_release($slot);
        }
    }
    if (!is_file($file)) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . (string)filesize($file));
    @readfile($file);
    exit;
}

function tn_video_probe_worker(string $jobId, array $opts, callable $progress, callable $cancelled): array
{
    $db = tn_media_db();
    if (!$db) throw new RuntimeException('媒体数据库不可用');
    $limit = max(1, min(10000, (int)($opts['limit'] ?? 5000)));
    $stmt = $db->prepare('SELECT m.path FROM media m LEFT JOIN media_video v ON v.path=m.path
        WHERE m.kind="video" AND (v.path IS NULL OR v.error IS NOT NULL OR v.probed_at IS NULL)
        ORDER BY m.taken_at DESC LIMIT :lim');
    $stmt->bindValue(':lim', $limit, SQLITE3_INTEGER);
    $res = $stmt->execute();
    $paths = [];
    while ($res && ($row = $res->fetchArray(SQLITE3_ASSOC))) $paths[] = (string)$row['path'];
    $stmt->close();
    @proc_nice(19);
    @shell_exec('ionice -c 3 -p ' . (int)getmypid() . ' 2>/dev/null');
    $done = 0;
    foreach ($paths as $p) {
        if ($cancelled()) throw new RuntimeException('任务已取消');
        tn_video_meta($p, true);
        $done++;
        $progress($done, count($paths), '视频信息 · ' . basename($p));
    }
    return ['probed' => $done, 'total' => count($paths)];
}
