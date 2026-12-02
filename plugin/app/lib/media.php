<?php
/**
 * Media pipeline: persistent thumbnail cache, embedded preview extraction,
 * cwebp generation, and (below) the SQLite media library.
 */
declare(strict_types=1);

require_once __DIR__ . '/exif.php';
require_once __DIR__ . '/files.php'; // tn_safe_path

function tn_media_cfg(): array
{
    $cfg = tn_config();
    $m = $cfg['media'] ?? [];
    return is_array($m) ? $m : [];
}

function tn_media_cache_root(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }
    $cfg = tn_media_cfg();
    $preferred = (string)($cfg['cache_dir'] ?? '/mnt/cache/.tanknas-media');
    $allowed = str_starts_with($preferred, '/mnt/cache/') || str_starts_with($preferred, '/var/tmp/tanknas/');
    if (!$allowed) {
        $preferred = '/mnt/cache/.tanknas-media';
    }
    if (!is_dir('/mnt/cache') || !is_writable('/mnt/cache')) {
        $preferred = '/var/tmp/tanknas/media';
    }
    foreach ([$preferred, $preferred . '/thumbs', $preferred . '/tmp', $preferred . '/db'] as $d) {
        @mkdir($d, 0777, true);
    }
    $root = is_dir($preferred . '/thumbs') && is_writable($preferred . '/thumbs') ? $preferred : '/var/tmp/tanknas/media';
    foreach ([$root, $root . '/thumbs', $root . '/tmp', $root . '/db'] as $d) {
        @mkdir($d, 0777, true);
    }
    return $root;
}

function tn_media_cache_dir(): string
{
    return tn_media_cache_root() . '/thumbs';
}

function tn_media_tmp_dir(): string
{
    return tn_media_cache_root() . '/tmp';
}

function tn_media_db_path(): string
{
    return tn_media_cache_root() . '/db/media.sqlite';
}

function tn_media_tier_width(string $tier): int
{
    return match ($tier) {
        'tiny' => 256,
        'card' => 512,
        'preview' => 1280,
        default => 512,
    };
}

function tn_media_tier_quality(string $tier): int
{
    return match ($tier) {
        'tiny' => 76,
        'card' => 72,
        'preview' => 76,
        default => 74,
    };
}

function tn_media_normalize_tier(string $tier): string
{
    if (!in_array($tier, ['tiny', 'card', 'preview'], true)) {
        return 'card';
    }
    return $tier;
}

function tn_media_is_image_ext(string $ext): bool
{
    return in_array(strtolower($ext), [
        'jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'avif', 'heic', 'heif',
        'nef', 'cr2', 'cr3', 'arw', 'dng', 'orf', 'rw2', 'raf', 'srw',
    ], true);
}

function tn_media_cache_base(string $path, string $tier): string
{
    $hash = sha1($path);
    $mtime = (int)@filemtime($path);
    $size = (int)@filesize($path);
    $dir = tn_media_cache_dir() . '/' . substr($hash, 0, 2);
    @mkdir($dir, 0777, true);
    return $dir . '/' . $hash . '-' . $mtime . '-' . $size . '-' . $tier;
}

function tn_media_cache_find(string $base): ?array
{
    foreach (['.webp' => 'image/webp', '.jpg' => 'image/jpeg', '.png' => 'image/png'] as $ext => $mime) {
        $f = $base . $ext;
        if (is_file($f) && filesize($f) > 0) {
            return ['file' => $f, 'mime' => $mime];
        }
    }
    return null;
}

/** Acquire one of two global image-generation slots (J4025 has two cores). */
function tn_media_slot(int $timeout = 20): mixed
{
    $dir = TN_TMP . '/locks';
    @mkdir($dir, 0777, true);
    $deadline = microtime(true) + $timeout;
    do {
        for ($i = 0; $i < 2; $i++) {
            $fp = @fopen($dir . '/thumb' . $i . '.lock', 'c');
            if (!$fp) {
                continue;
            }
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                return $fp;
            }
            fclose($fp);
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    return null;
}

function tn_media_slot_release(mixed $slot): void
{
    if (is_resource($slot)) {
        @flock($slot, LOCK_UN);
        @fclose($slot);
    }
}

function tn_media_exec_image(array $argv, int $timeout = 45): array
{
    $nice = is_executable('/usr/bin/nice') ? ['/usr/bin/nice', '-n', '19'] : [];
    $io = is_executable('/usr/bin/ionice') ? ['/usr/bin/ionice', '-c', '3'] : [];
    [$rc, $out] = tn_cmd(array_merge($nice, $io, $argv), $timeout);
    if ($rc !== 0 && $io) {
        // ionice can be unavailable in some containers; retry without it.
        [$rc, $out] = tn_cmd(array_merge($nice, $argv), $timeout);
    }
    return [$rc, $out];
}

function tn_media_rotate_jpeg(string $src, int $orientation, string $dest): bool
{
    $args = match ($orientation) {
        3 => ['-rotate', '180'],
        5 => ['-transpose'],
        6 => ['-rotate', '90'],
        7 => ['-transverse'],
        8 => ['-rotate', '270'],
        default => [],
    };
    if (!$args) {
        return copy($src, $dest);
    }
    [$rc] = tn_media_exec_image(array_merge(['/usr/bin/jpegtran', '-copy', 'none'], $args, ['-outfile', $dest, $src]), 30);
    return $rc === 0 && is_file($dest) && filesize($dest) > 0;
}

function tn_media_thumb_needs_rotate(array $meta, array $dims): bool
{
    $o = (int)($meta['orientation'] ?? 1);
    if (!in_array($o, [5, 6, 7, 8], true)) {
        return false;
    }
    $tw = (int)($dims[0] ?? 0);
    $th = (int)($dims[1] ?? 0);
    if ($tw <= 0 || $th <= 0) {
        return false;
    }
    $displayPortrait = $th > $tw;
    $mw = (int)($meta['width'] ?? 0);
    $mh = (int)($meta['height'] ?? 0);
    // Orientations 5-8 swap the stored width/height. If the stored image is
    // landscape, the displayed image is portrait (and vice versa).
    $shouldPortrait = ($mw > 0 && $mh > 0) ? ($mw > $mh) : true;
    return $displayPortrait !== $shouldPortrait;
}

function tn_media_bytes_to_temp(string $bytes, string $suffix = '.jpg'): ?string
{
    $tmp = tn_media_tmp_dir() . '/' . bin2hex(random_bytes(8)) . $suffix;
    if (@file_put_contents($tmp, $bytes) === false) {
        return null;
    }
    return $tmp;
}

function tn_media_aspect_close(?array $a, ?array $b): bool
{
    if (!$a || !$b || count($a) < 2 || count($b) < 2) {
        return true;
    }
    $ra = (float)$a[0] / max(1, (float)$a[1]);
    $rb = (float)$b[0] / max(1, (float)$b[1]);
    if ($ra <= 0 || $rb <= 0) {
        return true;
    }
    return abs(log($ra / $rb)) < log(1.25);
}

function tn_media_extract_meta_jpeg(string $path, array $meta, string $which = 'thumb'): ?string
{
    $off = (int)($meta[$which . '_offset'] ?? 0);
    $len = (int)($meta[$which . '_length'] ?? 0);
    if ($off <= 0 || $len <= 0) {
        return null;
    }
    return tn_exif_read_jpeg_block($path, $off, $len);
}

function tn_media_cwebp(string $src, string $destBase, int $width, int $quality): ?string
{
    $dest = $destBase . '.webp';
    $tmp = $dest . '.tmp.' . bin2hex(random_bytes(4));
    $argv = ['/usr/bin/cwebp', '-quiet', '-q', (string)$quality, '-resize', (string)$width, '0', '-metadata', 'none', $src, '-o', $tmp];
    [$rc] = tn_media_exec_image($argv, 60);
    if ($rc === 0 && is_file($tmp) && filesize($tmp) > 0) {
        if (@rename($tmp, $dest)) {
            return $dest;
        }
    }
    @unlink($tmp);
    return null;
}

function tn_media_gd_fallback(string $src, string $destBase, int $width, int $quality, int $orientation = 1): ?string
{
    $raw = @file_get_contents($src);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $img = @imagecreatefromstring($raw);
    if (!$img) {
        return null;
    }
    if ($orientation > 1) {
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rot = @imagerotate($img, $angle, 0);
            if ($rot) {
                imagedestroy($img);
                $img = $rot;
            }
        }
    }
    $sw = imagesx($img);
    $sh = imagesy($img);
    $scale = min(1, $width / max(1, $sw));
    $dw = max(1, (int)round($sw * $scale));
    $dh = max(1, (int)round($sh * $scale));
    $dst = imagecreatetruecolor($dw, $dh);
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $dw, $dh, $white);
    imagecopyresampled($dst, $img, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
    $file = $destBase . '.jpg';
    $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
    $ok = @imagejpeg($dst, $tmp, $quality);
    imagedestroy($dst);
    imagedestroy($img);
    if ($ok && is_file($tmp) && filesize($tmp) > 0 && @rename($tmp, $file)) {
        return $file;
    }
    @unlink($tmp);
    return null;
}

/**
 * Generate a thumbnail. Returns ['file'=>..., 'mime'=>...] or null.
 */
function tn_media_generate(string $path, string $tier): ?array
{
    $base = tn_media_cache_base($path, $tier);
    $existing = tn_media_cache_find($base);
    if ($existing) {
        return $existing;
    }
    $meta = tn_exif_probe($path);
    $width = tn_media_tier_width($tier);
    $quality = tn_media_tier_quality($tier);
    $orientation = (int)($meta['orientation'] ?? 1);
    $cleanup = [];

    try {
        if ($tier === 'tiny') {
            $which = ((int)($meta['thumb_length'] ?? 0) > 0) ? 'thumb' : 'preview';
            $bytes = tn_media_extract_meta_jpeg($path, $meta, $which);
            if (is_string($bytes) && strlen($bytes) > 4096) {
                $dims = tn_exif_jpeg_dims_data($bytes);
                if ($dims && max($dims[0], $dims[1]) >= 160 && max($dims[0], $dims[1]) <= 640) {
                    $tmp = tn_media_bytes_to_temp($bytes);
                    if ($tmp) {
                        $cleanup[] = $tmp;
                        $file = null;
                        $rotate = tn_media_thumb_needs_rotate($meta, $dims);
                        if ($rotate && tn_media_rotate_jpeg($tmp, $orientation, $tmp . '.rot.jpg')) {
                            $cleanup[] = $tmp . '.rot.jpg';
                            $file = $tmp . '.rot.jpg';
                        } else {
                            $file = $tmp;
                        }
                        $dest = $base . '.jpg';
                        if (@copy($file, $dest . '.tmp') && @rename($dest . '.tmp', $dest)) {
                            return ['file' => $dest, 'mime' => 'image/jpeg'];
                        }
                    }
                }
            }
        }

        $sources = [];
        if (!empty($meta['raw'])) {
            // Prefer the smaller embedded JPEG, but keep both as fallbacks:
            // some CR2 previews are 14-bit lossless JPEGs that libwebp cannot read.
            $order = [];
            if ($tier !== 'preview' && (int)($meta['thumb_length'] ?? 0) > 0
                && tn_media_aspect_close($meta['thumb_dims'] ?? null, $meta['preview_dims'] ?? null)) {
                $order[] = 'thumb';
            }
            $order[] = 'preview';
            if (!in_array('thumb', $order, true)) {
                $order[] = 'thumb';
            }
            foreach ($order as $which) {
                $bytes = tn_media_extract_meta_jpeg($path, $meta, $which);
                if (!is_string($bytes) || strlen($bytes) < 4096) {
                    continue;
                }
                $tmp = tn_media_bytes_to_temp($bytes);
                if ($tmp) {
                    $cleanup[] = $tmp;
                    $sources[] = ['src' => $tmp, 'orientation' => $orientation];
                }
            }
        } else {
            $sources[] = ['src' => $path, 'orientation' => $orientation];
        }

        $actualWidth = (int)($meta['width'] ?? 0);
        $target = $actualWidth > 0 ? min($width, $actualWidth) : $width;
        foreach ($sources as $candidate) {
            $src = $candidate['src'];
            $sourceOrientation = (int)$candidate['orientation'];
            if ($sourceOrientation > 1 && in_array(strtolower(pathinfo($src, PATHINFO_EXTENSION)), ['jpg', 'jpeg'], true)) {
                $rotated = tn_media_tmp_dir() . '/' . bin2hex(random_bytes(6)) . '.jpg';
                if (tn_media_rotate_jpeg($src, $sourceOrientation, $rotated)) {
                    $src = $rotated;
                    $cleanup[] = $rotated;
                    $sourceOrientation = 1;
                }
            }
            $webp = tn_media_cwebp($src, $base, max(64, $target), $quality);
            if ($webp) {
                return ['file' => $webp, 'mime' => 'image/webp'];
            }
            $jpg = tn_media_gd_fallback($src, $base, max(64, $target), $quality, $sourceOrientation);
            if ($jpg) {
                return ['file' => $jpg, 'mime' => 'image/jpeg'];
            }
        }
        return null;
    } finally {
        foreach ($cleanup as $f) {
            @unlink($f);
        }
    }
}

/**
 * Serve a thumbnail (with ETag/304 and a per-key/global generation lock).
 */
function tn_media_thumb_serve(string $path, string $tier): void
{
    $tier = tn_media_normalize_tier($tier);
    $p = tn_safe_path($path);
    if (!is_file($p)) {
        http_response_code(404);
        exit;
    }
    $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
    if (!tn_media_is_image_ext($ext)) {
        http_response_code(404);
        exit;
    }
    $mtime = (int)@filemtime($p);
    $size = (int)@filesize($p);
    $etag = '"' . sha1($p . '|' . $mtime . '|' . $size . '|' . $tier) . '"';
    $base = tn_media_cache_base($p, $tier);
    $cached = tn_media_cache_find($base);

    header('Cache-Control: public, max-age=31536000, immutable');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('ETag: ' . $etag);
    if ($cached && (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag)) {
        http_response_code(304);
        exit;
    }
    if (!$cached) {
        $slot = tn_media_slot(20);
        if ($slot === null) {
            http_response_code(503);
            header('Retry-After: 2');
            exit;
        }
        try {
            $lock = @fopen($base . '.lock', 'c');
            if ($lock) {
                @flock($lock, LOCK_EX);
            }
            $cached = tn_media_cache_find($base);
            if (!$cached) {
                $cached = tn_media_generate($p, $tier);
            }
            if ($lock) {
                @flock($lock, LOCK_UN);
                fclose($lock);
            }
        } finally {
            tn_media_slot_release($slot);
        }
    }
    if (!$cached) {
        http_response_code(404);
        exit;
    }
    $f = $cached['file'];
    header('Content-Type: ' . $cached['mime']);
    header('Content-Length: ' . (string)filesize($f));
    @readfile($f);
    exit;
}

/** Resolve legacy ?w= values to a tier. */
function tn_media_tier_from_width(int $w): string
{
    if ($w <= 256) return 'tiny';
    if ($w <= 640) return 'card';
    return 'preview';
}

/** Probe metadata for the media index. */
function tn_media_probe_meta(string $path): array
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $video = in_array($ext, ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg'], true);
    if ($video) {
        return [
            'kind' => 'video', 'width' => null, 'height' => null, 'orientation' => 1,
            'taken_at' => null, 'camera' => '', 'raw' => false,
        ];
    }
    $probe = tn_exif_probe($path);
    $camera = trim(($probe['make'] ?? '') . ' ' . ($probe['model'] ?? ''));
    return [
        'kind' => 'image',
        'width' => $probe['width'] ?? null,
        'height' => $probe['height'] ?? null,
        'orientation' => (int)($probe['orientation'] ?? 1) ?: 1,
        'taken_at' => $probe['taken_at'] ?? null,
        'camera' => $camera,
        'raw' => (bool)($probe['raw'] ?? false),
    ];
}
