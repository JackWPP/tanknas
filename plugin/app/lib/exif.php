<?php
/**
 * Lightweight EXIF / TIFF / RAW metadata reader.
 * No PHP exif extension is available on this Unraid build, so we only parse the
 * tags we need: orientation, capture time, camera, dimensions and embedded JPEG
 * preview offsets (used by the media thumbnail pipeline).
 */
declare(strict_types=1);

function tn_exif_u16(string $d, int $off, bool $le): int
{
    if ($off < 0 || strlen($d) < $off + 2) {
        return 0;
    }
    $v = unpack($le ? 'v' : 'n', substr($d, $off, 2));
    return $v ? (int)$v[1] : 0;
}

function tn_exif_u32(string $d, int $off, bool $le): int
{
    if ($off < 0 || strlen($d) < $off + 4) {
        return 0;
    }
    $v = unpack($le ? 'V' : 'N', substr($d, $off, 4));
    return $v ? (int)$v[1] : 0;
}

function tn_exif_type_size(int $type): int
{
    return match ($type) {
        1, 2, 6, 7 => 1,
        3, 8 => 2,
        4, 9, 11 => 4,
        5, 10, 12 => 8,
        default => 0,
    };
}

function tn_exif_values(string $bin, int $type, int $count, bool $le): array
{
    $out = [];
    $count = min($count, 4096);
    for ($i = 0; $i < $count; $i++) {
        $p = $i * tn_exif_type_size($type);
        if ($type === 1 || $type === 7) {
            $out[] = ord($bin[$p] ?? "\0");
        } elseif ($type === 2) {
            $out[] = substr($bin, $p, 1);
        } elseif ($type === 3) {
            $out[] = tn_exif_u16($bin, $p, $le);
        } elseif ($type === 4 || $type === 9) {
            $out[] = tn_exif_u32($bin, $p, $le);
        } elseif ($type === 5 || $type === 10) {
            $a = tn_exif_u32($bin, $p, $le);
            $b = tn_exif_u32($bin, $p + 4, $le);
            $out[] = $b > 0 ? $a / $b : 0;
        } else {
            $out[] = null;
        }
    }
    return $out;
}

function tn_exif_date(?string $s): ?int
{
    if (!is_string($s) || $s === '') {
        return null;
    }
    if (!preg_match('/^(\d{4})[:\-](\d{2})[:\-](\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $s, $m)) {
        return null;
    }
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return null;
    }
    $ts = mktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
    return $ts === false ? null : $ts;
}

function tn_exif_clean(?string $s): string
{
    return trim(str_replace("\0", '', (string)$s));
}

/**
 * Walk a TIFF structure starting at $fileBase and return metadata + JPEG previews.
 * Works for JPEG APP1 (fileBase points at the TIFF header) and RAW files (0).
 */
function tn_exif_tiff_meta(string $path, int $fileBase = 0): array
{
    $meta = [
        'orientation' => 1,
        'taken_at' => null,
        'make' => '',
        'model' => '',
        'width' => null,
        'height' => null,
        'thumb_offset' => null,
        'thumb_length' => null,
        'preview_offset' => null,
        'preview_length' => null,
        'thumb_dims' => null,
        'preview_dims' => null,
        'image_dims' => null,
    ];
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return $meta;
    }
    try {
        $head = @fread($fh, 16);
        if (strlen($head) < 8 || $fileBase > 0 && fseek($fh, $fileBase) !== 0) {
            return $meta;
        }
        if ($fileBase > 0) {
            $head = @fread($fh, 16);
        }
        $le = substr($head, 0, 2) === 'II';
        $magic = tn_exif_u16($head, 2, $le);
        if ($magic !== 42) {
            return $meta;
        }
        $ifd0 = tn_exif_u32($head, 4, $le);
        $visited = [];
        $candidates = [];

        $readAt = static function (int $off, int $len) use ($fh, $fileBase): string {
            if ($len <= 0 || $len > 2 * 1024 * 1024) {
                return '';
            }
            if (@fseek($fh, $fileBase + $off) !== 0) {
                return '';
            }
            $s = @fread($fh, $len);
            return is_string($s) ? $s : '';
        };

        $walk = function (int $off, int $depth) use (&$walk, &$visited, &$candidates, &$meta, $le, $readAt): void {
            if ($off <= 0 || $depth > 4 || isset($visited[$off])) {
                return;
            }
            $visited[$off] = true;
            $head = $readAt($off, 2);
            if (strlen($head) < 2) {
                return;
            }
            $count = tn_exif_u16($head, 0, $le);
            if ($count <= 0 || $count > 512) {
                return;
            }
            $raw = $readAt($off + 2, $count * 12);
            if (strlen($raw) < $count * 12) {
                return;
            }
            $ifdCandidates = [];
            $exifIfd = 0;
            $subIfds = [];
            $compression = 0;
            for ($i = 0; $i < $count; $i++) {
                $e = substr($raw, $i * 12, 12);
                $tag = tn_exif_u16($e, 0, $le);
                $type = tn_exif_u16($e, 2, $le);
                $cnt = tn_exif_u32($e, 4, $le);
                $size = tn_exif_type_size($type) * $cnt;
                if ($size <= 0) {
                    continue;
                }
                if ($size <= 4) {
                    $bin = substr($e, 8, 4);
                } else {
                    $valOff = tn_exif_u32($e, 8, $le);
                    $bin = $readAt($valOff, min($size, 1024 * 1024));
                }
                $vals = tn_exif_values($bin, $type, $cnt, $le);
                switch ($tag) {
                    case 0x0112: // Orientation
                        $meta['orientation'] = (int)($vals[0] ?? 1) ?: 1;
                        break;
                    case 0x010F: // Make
                        if ($meta['make'] === '') $meta['make'] = tn_exif_clean(implode('', array_map('strval', $vals)));
                        break;
                    case 0x0110: // Model
                        if ($meta['model'] === '') $meta['model'] = tn_exif_clean(implode('', array_map('strval', $vals)));
                        break;
                    case 0x0132: // DateTime
                    case 0x9003: // DateTimeOriginal
                        if ($meta['taken_at'] === null) $meta['taken_at'] = tn_exif_date(tn_exif_clean(implode('', array_map('strval', $vals))));
                        break;
                    case 0x8769: // Exif IFD
                        $exifIfd = (int)($vals[0] ?? 0);
                        break;
                    case 0x014A: // SubIFDs
                        foreach ($vals as $v) if (is_int($v) && $v > 0) $subIfds[] = $v;
                        break;
                    case 0x0103: // Compression
                        $compression = (int)($vals[0] ?? 0);
                        break;
                    case 0x0100: // ImageWidth
                        if ($meta['width'] === null) $meta['width'] = (int)($vals[0] ?? 0) ?: null;
                        break;
                    case 0x0101: // ImageLength
                        if ($meta['height'] === null) $meta['height'] = (int)($vals[0] ?? 0) ?: null;
                        break;
                    case 0x0201: // JPEGInterchangeFormat
                        $ifdCandidates['off'] = (int)($vals[0] ?? 0);
                        break;
                    case 0x0202: // JPEGInterchangeFormatLength
                        $ifdCandidates['len'] = (int)($vals[0] ?? 0);
                        break;
                    case 0x0111: // StripOffsets (JPEG preview in some RAW)
                        $ifdCandidates['strip_off'] = (int)($vals[0] ?? 0);
                        break;
                    case 0x0117: // StripByteCounts
                        $ifdCandidates['strip_len'] = (int)($vals[0] ?? 0);
                        break;
                }
            }
            if (!empty($ifdCandidates['off']) && !empty($ifdCandidates['len'])) {
                $candidates[] = [(int)$ifdCandidates['off'], (int)$ifdCandidates['len']];
            }
            if (in_array($compression, [6, 7, 34892], true) && !empty($ifdCandidates['strip_off']) && !empty($ifdCandidates['strip_len'])) {
                $candidates[] = [(int)$ifdCandidates['strip_off'], (int)$ifdCandidates['strip_len']];
            }
            if ($exifIfd > 0) {
                $walk($exifIfd, $depth + 1);
            }
            foreach ($subIfds as $s) {
                $walk($s, $depth + 1);
            }
            $next = tn_exif_u32($readAt($off + 2 + $count * 12, 4), 0, $le);
            if ($next > 0) {
                $walk($next, $depth); // IFD1: thumbnail, do not increase depth
            }
        };
        $walk($ifd0, 0);

        // Validate candidate JPEGs and read their dimensions.
        $seen = [];
        $valid = [];
        foreach ($candidates as [$off, $len]) {
            if ($len < 4096 || $off <= 0 || isset($seen[$off . ':' . $len])) {
                continue;
            }
            $seen[$off . ':' . $len] = true;
            $sig = $readAt($off, 3);
            if (strlen($sig) < 3 || substr($sig, 0, 2) !== "\xFF\xD8") {
                continue;
            }
            $probe = $readAt($off, min($len, 65536));
            $dims = tn_exif_jpeg_dims_data($probe);
            if (!$dims) {
                $dims = tn_exif_jpeg_dims_data($readAt($off, min($len, 524288)));
            }
            $valid[] = [
                'off' => $off,
                'len' => $len,
                'w' => $dims[0] ?? null,
                'h' => $dims[1] ?? null,
            ];
        }
        if ($valid) {
            usort($valid, fn($a, $b) => $b['len'] <=> $a['len']);
            $preview = $valid[0];
            $thumb = null;
            foreach ($valid as $v) {
                $w = (int)($v['w'] ?? 0);
                $h = (int)($v['h'] ?? 0);
                if ($w > 0 && $h > 0 && max($w, $h) <= 512 && $v['len'] >= 4096) {
                    if ($thumb === null || $v['len'] > $thumb['len']) {
                        $thumb = $v;
                    }
                }
            }
            if ($thumb === null) {
                foreach ($valid as $v) {
                    if ($v !== $preview) {
                        $thumb = $v;
                    }
                }
            }
            if ($preview) {
                $meta['preview_offset'] = $fileBase + $preview['off'];
                $meta['preview_length'] = $preview['len'];
                $meta['preview_dims'] = $preview['w'] ? [$preview['w'], $preview['h']] : null;
            }
            if ($thumb) {
                $meta['thumb_offset'] = $fileBase + $thumb['off'];
                $meta['thumb_length'] = $thumb['len'];
                $meta['thumb_dims'] = $thumb['w'] ? [$thumb['w'], $thumb['h']] : null;
            }
        }
        if ($meta['width'] === null && $meta['preview_dims']) {
            [$meta['width'], $meta['height']] = $meta['preview_dims'];
        }
        return $meta;
    } finally {
        fclose($fh);
    }
}

/** Parse the Exif APP1 segment of a JPEG; returns tiff metadata or defaults. */
/** Parse JPEG SOF dimensions from an in-memory header (no getimagesize allocation). */
function tn_exif_jpeg_dims_data(string $head): ?array
{
    if (strlen($head) < 4 || substr($head, 0, 2) !== "\xFF\xD8") {
        return null;
    }
    $sof = [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF];
    $pos = 2;
    $len = strlen($head);
    while ($pos + 4 <= $len) {
        if (ord($head[$pos]) !== 0xFF) {
            break;
        }
        $marker = ord($head[$pos + 1]);
        $pos += 2;
        if ($marker === 0xD8 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
            continue;
        }
        if ($marker === 0xD9 || $marker === 0xDA) {
            break;
        }
        if ($pos + 2 > $len) {
            break;
        }
        $segLen = tn_exif_u16($head, $pos, false);
        if ($segLen < 2) {
            break;
        }
        if (in_array($marker, $sof, true) && $pos + 7 <= $len) {
            $h = tn_exif_u16($head, $pos + 3, false);
            $w = tn_exif_u16($head, $pos + 5, false);
            if ($w > 0 && $h > 0) {
                return [$w, $h];
            }
        }
        $pos += $segLen;
    }
    return null;
}

/** Read JPEG SOF dimensions without getimagesize() (avoids huge allocations on malformed files). */
function tn_exif_jpeg_dims(string $path): ?array
{
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return null;
    }
    $head = @fread($fh, 524288);
    fclose($fh);
    return is_string($head) ? tn_exif_jpeg_dims_data($head) : null;
}

function tn_exif_jpeg_meta(string $path): array
{
    $default = [
        'orientation' => 1, 'taken_at' => null, 'make' => '', 'model' => '',
        'thumb_offset' => null, 'thumb_length' => null, 'preview_offset' => null,
        'preview_length' => null, 'thumb_dims' => null, 'preview_dims' => null,
        'width' => null, 'height' => null,
    ];
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return $default;
    }
    $head = @fread($fh, 131072);
    fclose($fh);
    if (!is_string($head) || strlen($head) < 4 || substr($head, 0, 2) !== "\xFF\xD8") {
        return $default;
    }
    $dims = tn_exif_jpeg_dims_data($head);
    if ($dims) {
        $default['width'] = $dims[0];
        $default['height'] = $dims[1];
    }
    $pos = 2;
    $len = strlen($head);
    while ($pos + 4 <= $len) {
        if (ord($head[$pos]) !== 0xFF) {
            break;
        }
        $marker = ord($head[$pos + 1]);
        $pos += 2;
        if ($marker === 0xD8 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
            continue;
        }
        if ($marker === 0xDA) {
            break;
        }
        if ($pos + 2 > $len) {
            break;
        }
        $segLen = tn_exif_u16($head, $pos, false);
        if ($segLen < 2) {
            break;
        }
        if ($marker === 0xE1 && $pos + 8 <= $len) {
            $seg = substr($head, $pos + 2, min($segLen - 2, 64));
            if (str_starts_with($seg, "Exif\0\0")) {
                $meta = tn_exif_tiff_meta($path, $pos + 8);
                $merged = array_merge($default, $meta);
                if ($dims) {
                    // The SOF dimensions are authoritative for the JPEG itself.
                    $merged['width'] = $dims[0];
                    $merged['height'] = $dims[1];
                }
                return $merged;
            }
        }
        $pos += $segLen;
    }
    return $default;
}

/** Safe dimensions for PNG/GIF/BMP without getimagesize(). */
function tn_exif_raster_dims(string $path): ?array
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    $head = @fread($fh, 64);
    fclose($fh);
    if (!is_string($head) || strlen($head) < 10) return null;
    if ($ext === 'png' && substr($head, 0, 8) === "\x89PNG\r\n\x1a\n") {
        $w = unpack('N', substr($head, 16, 4))[1] ?? 0;
        $h = unpack('N', substr($head, 20, 4))[1] ?? 0;
        return ($w > 0 && $h > 0) ? [$w, $h] : null;
    }
    if ($ext === 'gif' && substr($head, 0, 3) === 'GIF') {
        $w = unpack('v', substr($head, 6, 2))[1] ?? 0;
        $h = unpack('v', substr($head, 8, 2))[1] ?? 0;
        return ($w > 0 && $h > 0) ? [$w, $h] : null;
    }
    if ($ext === 'bmp' && substr($head, 0, 2) === 'BM') {
        $w = unpack('l', substr($head, 18, 4))[1] ?? 0;
        $h = unpack('l', substr($head, 22, 4))[1] ?? 0;
        return ($w !== 0 && $h !== 0) ? [abs($w), abs($h)] : null;
    }
    return null;
}

function tn_exif_is_raw(string $ext): bool
{
    return in_array(strtolower($ext), ['nef', 'cr2', 'cr3', 'arw', 'dng', 'orf', 'rw2', 'raf', 'srw'], true);
}

/**
 * Unified probe for image files: dimensions, orientation, date, camera, preview.
 */
function tn_exif_probe(string $path): array
{
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $out = [
        'kind' => 'image', 'ext' => $ext, 'width' => null, 'height' => null,
        'orientation' => 1, 'taken_at' => null, 'make' => '', 'model' => '',
        'thumb_offset' => null, 'thumb_length' => null, 'thumb_dims' => null,
        'preview_offset' => null, 'preview_length' => null, 'preview_dims' => null,
        'raw' => false,
    ];
    if ($ext === 'jpg' || $ext === 'jpeg') {
        $exif = tn_exif_jpeg_meta($path);
        return array_merge($out, $exif);
    }
    if (tn_exif_is_raw($ext)) {
        $exif = tn_exif_tiff_meta($path, 0);
        $out = array_merge($out, $exif);
        $out['raw'] = true;
        // RAW files often carry ImageWidth tags for a small preview IFD; the
        // embedded main preview is the useful aspect ratio for the gallery.
        if (!empty($out['preview_dims'][0]) && !empty($out['preview_dims'][1])) {
            [$out['width'], $out['height']] = $out['preview_dims'];
        }
        return $out;
    }
    if (in_array($ext, ['png', 'gif', 'bmp'], true)) {
        $dims = tn_exif_raster_dims($path);
        if ($dims) {
            $out['width'] = $dims[0];
            $out['height'] = $dims[1];
        }
        return $out;
    }
    if (in_array($ext, ['webp', 'avif'], true)) {
        $info = @getimagesize($path);
        if ($info) {
            $out['width'] = $info[0];
            $out['height'] = $info[1];
        }
        return $out;
    }
    if (in_array($ext, ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg'], true)) {
        $out['kind'] = 'video';
    }
    return $out;
}

/** Extract an embedded JPEG by offset/length, validating SOI/EOI. */
function tn_exif_read_jpeg_block(string $path, int $offset, int $length): ?string
{
    if ($offset <= 0 || $length < 1024) {
        return null;
    }
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return null;
    }
    try {
        if (@fseek($fh, $offset) !== 0) {
            return null;
        }
        $len = min($length, 32 * 1024 * 1024);
        $data = @fread($fh, $len);
        if (!is_string($data) || strlen($data) < 1024) {
            return null;
        }
        if (substr($data, 0, 2) !== "\xFF\xD8") {
            return null;
        }
        $end = strrpos($data, "\xFF\xD9");
        if ($end !== false) {
            $data = substr($data, 0, $end + 2);
        }
        return $data;
    } finally {
        fclose($fh);
    }
}
