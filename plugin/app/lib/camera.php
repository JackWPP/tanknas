<?php
/**
 * 监控回放：索引 NAS 上的小米摄像头录像，并提供时间轴 / 流 / 封面。
 *
 * 小米 NAS 存储的实际布局（社区资料 + 本机实测）：
 *   <root>/xiaomi_camera_videos/<摄像头ID>/<YYYYMMDDHH>/<分>M<秒>S_<unix时间戳>.mp4
 *   例：xiaomi_camera_videos/78DF7223B762/2026102500/09M20S_1792858160.mp4
 *
 *   - 目录名给到「小时」，文件名给分秒，时间戳是权威起点
 *   - 部分固件会省掉 xiaomi_camera_videos 这层，或只到 YYYYMMDD
 *
 * 索引策略（重要）：
 *   500G 按 1 分钟一段 ≈ 8 万个文件，全量扫描 + 单文件 JSON 索引会撑爆
 *   PHP 内存和请求耗时。所以改成两级增量缓存：
 *     camera/manifest.json        每个目录一行聚合（摄像头/日期/段数/字节/mtime）
 *     camera/dirs/<md5>.json      单个目录的片段明细
 *   扫描时只 stat 目录，mtime 没变就直接复用，只有正在写入的那个小时目录
 *   会被重新解析。单次请求的内存只和「一天」有关，与总容量无关。
 */
declare(strict_types=1);

require_once __DIR__ . '/media.php';
require_once __DIR__ . '/media_video.php';

const TN_CAMERA_TTL = 60;              // 清单缓存秒数
const TN_CAMERA_EXT = ['mp4', 'm4v', 'mov', 'avi', 'mkv', 'ts', 'flv'];
const TN_CAMERA_MAX_GAP = 1800;        // 超过 30 分钟视为空档，不算连续录制
const TN_CAMERA_LIVE_WINDOW = 900;     // 15 分钟内写过的才算「正在录」

function tn_camera_cfg(): array
{
    $cfg = tn_config();
    $c = $cfg['camera'] ?? [];
    return is_array($c) ? $c : [];
}

/** 配置的录像根目录 + 实际的摄像头父目录（自动识别 xiaomi_camera_videos 层）。 */
function tn_camera_roots(): array
{
    $raw = tn_camera_cfg()['roots'] ?? ['/mnt/camera'];
    if (!is_array($raw)) {
        $raw = ['/mnt/camera'];
    }
    $out = [];
    foreach ($raw as $root) {
        if (!is_string($root) || $root === '') {
            continue;
        }
        $root = rtrim($root, '/');
        // 只允许挂载点内的路径，防止配置被写成系统目录
        if (!str_starts_with($root . '/', '/mnt/') && !str_starts_with($root . '/', '/var/tmp/tanknas/')) {
            continue;
        }
        // 两种布局都要扫：
        //   <root>/xiaomi_camera_videos/<摄像头>/...   米家标准布局
        //   <root>/<摄像头>/...                        部分固件（如 XiaomiCamera_00_<MAC>）直接写在根下
        // 只认 nested 会漏掉另一种，实测两种同时存在。
        $out[] = ['root' => $root, 'base' => $root];
        $nested = $root . '/xiaomi_camera_videos';
        if (is_dir($nested)) {
            $out[] = ['root' => $root, 'base' => $nested];
        }
    }
    return $out;
}

function tn_camera_cache_dir(): string
{
    $dir = tn_media_cache_root() . '/camera';
    @mkdir($dir . '/dirs', 0777, true);
    return $dir;
}

function tn_camera_manifest_path(): string
{
    return tn_camera_cache_dir() . '/manifest.json';
}

function tn_camera_dir_file(string $dir): string
{
    return tn_camera_cache_dir() . '/dirs/' . md5($dir) . '.json';
}

function tn_camera_name(string $id): string
{
    $names = tn_camera_cfg()['names'] ?? [];
    if (is_array($names) && isset($names[$id]) && is_string($names[$id]) && trim($names[$id]) !== '') {
        return trim($names[$id]);
    }
    // XiaomiCamera_00_B888807C6760 -> B888807C6760，默认名干净些
    if (preg_match('/^XiaomiCamera_\d+_([0-9A-Za-z]+)$/', $id, $m)) {
        return $m[1];
    }
    return $id;
}

/* ------------------------------------------------------------------ *
 * 清单 / 增量扫描
 * ------------------------------------------------------------------ */

/**
 * @return array{scanned_at:int, cameras:array<string,array>, dirs:array<string,array>}
 */
function tn_camera_index(bool $force = false): array
{
    static $memo = null;
    static $memoForce = false;
    if ($memo !== null && (!$force || $memoForce)) {
        return $memo;
    }
    $file = tn_camera_manifest_path();
    if (!$force) {
        $mt = (int)@filemtime($file);
        if ($mt > 0 && (time() - $mt) < TN_CAMERA_TTL) {
            $raw = @file_get_contents($file);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && isset($decoded['cameras'])) {
                return $memo = $decoded;
            }
        }
    }
    $data = tn_camera_scan($force);
    $tmp = $file . '.tmp';
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, $file);
    } else {
        @unlink($tmp);
    }
    $memoForce = $force;
    return $memo = $data;
}

function tn_camera_scan(bool $force = false): array
{
    $old = [];
    if (!$force) {
        $raw = @file_get_contents(tn_camera_manifest_path());
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded) && isset($decoded['dirs']) && is_array($decoded['dirs'])) {
            $old = $decoded['dirs'];
        }
    }

    $dirs = [];          // dirpath => 聚合信息
    $cameras = [];       // id => 聚合信息
    $seen = [];

    foreach (tn_camera_roots() as $r) {
        $base = $r['base'];
        if (!is_dir($base) || !is_readable($base)) {
            continue;
        }
        $entries = @scandir($base) ?: [];
        $camDirs = [];
        $dateAtRoot = false;
        foreach ($entries as $e) {
            if ($e === '' || $e[0] === '.') {
                continue;
            }
            $full = $base . '/' . $e;
            if (!is_dir($full)) {
                continue;
            }
            if (preg_match('/^\d{8}(\d{2})?$/', $e)) {
                $dateAtRoot = true;
                break;
            }
            $camDirs[$e] = $full;
        }
        if ($dateAtRoot) {
            $camDirs[basename($base)] = $base;
        }

        foreach ($camDirs as $id => $cdir) {
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $cam = ['id' => $id, 'dir' => $cdir, 'count' => 0, 'bytes' => 0, 'first' => 0, 'last' => 0,
                'skew' => 0, 'skew_mtime' => 0, 'days' => []];

            /** @var array<int,array{0:array,1:?int}> $infos */
            $infos = [];

            // A) 按 <日期> / <日期><小时> 分目录的（米家标准布局）
            foreach (@scandir($cdir) ?: [] as $e) {
                if ($e === '' || $e[0] === '.') {
                    continue;
                }
                $full = $cdir . '/' . $e;
                if (!is_dir($full) || !preg_match('/^(\d{8})(\d{2})?$/', $e, $m)) {
                    continue;
                }
                $date = tn_camera_date_from_digits($m[1]);
                if ($date === null) {
                    continue;
                }
                $hour = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
                $info = tn_camera_dir_info($full, $date, $hour, $old[$full] ?? null, false);
                if ($info === null) {
                    continue;
                }
                $info['cam'] = $id;
                $dirs[$full] = $info;
                $infos[] = [$info, $hour];
            }

            // B) 直接堆在摄像头目录里的（XiaomiCamera_00_<MAC>/*.mp4）
            [$looseDirs, $looseInfos] = tn_camera_loose_infos($cdir, $id, $old, false);
            foreach ($looseDirs as $k => $v) {
                $dirs[$k] = $v;
            }
            foreach ($looseInfos as $li) {
                $infos[] = $li;
            }

            foreach ($infos as [$info, $hour]) {
                $date = (string)$info['date'];
                $cam['count'] += $info['count'];
                $cam['bytes'] += $info['bytes'];
                $cam['first'] = $cam['first'] === 0 ? $info['first'] : min($cam['first'], $info['first']);
                $cam['last'] = max($cam['last'], $info['last']);
                if ($info['mtime'] > $cam['skew_mtime'] && $info['skew'] !== 0) {
                    $cam['skew_mtime'] = $info['mtime'];
                    $cam['skew'] = $info['skew'];
                }
                if (!isset($cam['days'][$date])) {
                    $cam['days'][$date] = ['count' => 0, 'bytes' => 0, 'first' => 0, 'last' => 0, 'hours' => []];
                }
                $d = &$cam['days'][$date];
                $d['count'] += $info['count'];
                $d['bytes'] += $info['bytes'];
                $d['first'] = $d['first'] === 0 ? $info['first'] : min($d['first'], $info['first']);
                $d['last'] = max($d['last'], $info['last']);
                $d['hours'][$hour ?? (int)date('G', $info['first'])] = true;
                unset($d);
            }

            if ($cam['count'] === 0) {
                continue;
            }
            krsort($cam['days']);
            $cameras[$id] = $cam;
        }
    }
    ksort($cameras);

    // 清掉已经不存在的目录缓存
    foreach (array_keys($old) as $path) {
        if (!isset($dirs[$path])) {
            @unlink(tn_camera_dir_file($path));
        }
    }

    return ['scanned_at' => time(), 'cameras' => $cameras, 'dirs' => $dirs];
}

/** 单个录像目录的聚合信息；mtime 没变就复用旧结果。 */
function tn_camera_dir_info(string $dir, string $date, ?int $hour, ?array $cached, bool $force): ?array
{
    $mt = (int)@filemtime($dir);
    if (!$force && $cached !== null && (int)($cached['mtime'] ?? -1) === $mt) {
        $file = tn_camera_dir_file($dir);
        if (is_file($file)) {
            return $cached;
        }
    }

    $segs = [];
    foreach (@scandir($dir) ?: [] as $f) {
        if ($f === '' || $f[0] === '.') {
            continue;
        }
        $p = $dir . '/' . $f;
        if (!is_file($p)) {
            continue;
        }
        $seg = tn_camera_parse_segment($p, $date, $hour);
        if ($seg !== null) {
            $segs[] = $seg;
        }
    }
    if (!$segs) {
        return null;
    }
    usort($segs, static fn(array $a, array $b): int => $a['s'] <=> $b['s']);
    $segs = tn_camera_durations($segs);

    $bytes = 0;
    foreach ($segs as $s) {
        $bytes += $s['z'];
    }
    $last = $segs[count($segs) - 1];
    $info = [
        'date' => $date,
        'mtime' => $mt,
        'count' => count($segs),
        'bytes' => $bytes,
        'first' => $segs[0]['s'],
        'last' => $last['s'] + $last['d'],
        'skew' => tn_camera_skew($segs),
    ];

    $tmp = tn_camera_dir_file($dir) . '.tmp';
    $json = json_encode($segs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
        @rename($tmp, tn_camera_dir_file($dir));
    } else {
        @unlink($tmp);
    }
    return $info;
}

/**
 * 直接堆在摄像头目录下的片断（XiaomiCamera_00_<MAC>/00_<开始>_<结束>.mp4）。
 * 这类布局没有日期子目录，按文件名解析出的自然日分组，每组在缓存里用
 * "<目录>#<日期>" 作为键，和目录型条目共用同一套明细文件。
 *
 * @return array{0:array<string,array>,1:array<int,array{0:array,1:?int}>}
 */
function tn_camera_loose_infos(string $cdir, string $id, array $old, bool $force): array
{
    $byDay = [];
    foreach (@scandir($cdir) ?: [] as $e) {
        if ($e === '' || $e[0] === '.') {
            continue;
        }
        $full = $cdir . '/' . $e;
        if (is_dir($full)) {
            continue;
        }
        $seg = tn_camera_parse_segment($full, null, null);
        if ($seg !== null) {
            $byDay[$seg['day']][] = $seg;
        }
    }
    if (!$byDay) {
        return [[], []];
    }
    ksort($byDay);

    $dirs = [];
    $infos = [];
    foreach ($byDay as $date => $segs) {
        usort($segs, static fn(array $a, array $b): int => $a['s'] <=> $b['s']);
        $segs = tn_camera_durations($segs);
        $bytes = 0;
        $sig = [];
        foreach ($segs as $s) {
            $bytes += $s['z'];
            $sig[] = $s['n'] . ':' . $s['z'] . ':' . $s['m'];
        }
        $last = $segs[count($segs) - 1];
        $key = $cdir . '#' . $date;
        $hash = crc32(implode(',', $sig));
        $cached = $old[$key] ?? null;

        if ($force || $cached === null || (int)($cached['hash'] ?? 0) !== $hash || !is_file(tn_camera_dir_file($key))) {
            $tmp = tn_camera_dir_file($key) . '.tmp';
            $json = json_encode($segs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
                @rename($tmp, tn_camera_dir_file($key));
            } else {
                @unlink($tmp);
            }
        }

        $info = [
            'cam' => $id,
            'date' => $date,
            'mtime' => (int)@filemtime($cdir),
            'hash' => $hash,
            'count' => count($segs),
            'bytes' => $bytes,
            'first' => $segs[0]['s'],
            'last' => $last['s'] + $last['d'],
            'skew' => tn_camera_skew($segs),
        ];
        $dirs[$key] = $info;
        $infos[] = [$info, null];
    }
    return [$dirs, $infos];
}

function tn_camera_date_from_digits(string $d): ?string
{
    if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $m)) {
        return null;
    }
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return null;
    }
    return "{$m[1]}-{$m[2]}-{$m[3]}";
}

function tn_camera_parse_segment(string $path, ?string $dirDate, ?int $dirHour): ?array
{
    $name = basename($path);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, TN_CAMERA_EXT, true)) {
        return null;
    }
    $size = (int)@filesize($path);
    if ($size <= 0) {
        return null;
    }

    $start = null;
    $end = null;
    // 0) 起止时间都写在名字里：00_20261103125140_20261103130338.mp4
    if (preg_match('/(?<!\d)(\d{14})_(\d{14})(?!\d)/', $name, $m)) {
        $start = tn_camera_parse_14($m[1]);
        $e = tn_camera_parse_14($m[2]);
        if ($start !== null && $e !== null && $e > $start) {
            $end = $e;
        }
    }
    // 1) 小米原生：<分>M<秒>S_<时间戳>
    if ($start === null && preg_match('/(\d{1,2})M(\d{1,2})S[_-](\d{10})/', $name, $m)) {
        $start = (int)$m[3];
    }
    // 2) 文件名里任意 10 位时间戳
    if ($start === null && preg_match('/(?<!\d)(\d{10})(?!\d)/', $name, $m)) {
        $start = (int)$m[1];
    }
    // 3) 14 位日期时间
    if ($start === null && preg_match('/(?<!\d)(\d{14})(?!\d)/', $name, $m)) {
        $t = strtotime(substr($m[1], 0, 4) . '-' . substr($m[1], 4, 2) . '-' . substr($m[1], 6, 2)
            . ' ' . substr($m[1], 8, 2) . ':' . substr($m[1], 10, 2) . ':' . substr($m[1], 12, 2));
        $start = $t === false ? null : $t;
    }
    // 4) 目录日期 + 小时 + 文件名的 分M秒S
    if ($start === null && $dirDate !== null && preg_match('/(\d{1,2})M(\d{1,2})S/', $name, $m)) {
        $base = strtotime($dirDate . ' 00:00:00');
        if ($base !== false) {
            $start = $base + ($dirHour ?? 0) * 3600 + (int)$m[1] * 60 + (int)$m[2];
        }
    }
    // 5) 兜底：mtime
    if ($start === null) {
        $mt = (int)@filemtime($path);
        $start = $mt > 0 ? $mt : null;
    }
    if ($start === null || $start <= 0) {
        return null;
    }

    return [
        'p' => $path,
        'n' => $name,
        's' => $start,
        'z' => $size,
        'm' => (int)@filemtime($path),
        'e' => $end,
        'day' => date('Y-m-d', $start),
    ];
}

/** 把 14 位 YYYYMMDDHHMMSS 解析成本地时间戳。 */
function tn_camera_parse_14(string $s): ?int
{
    if (!preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})$/', $s, $m)) {
        return null;
    }
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return null;
    }
    $t = mktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
    return $t === false ? null : $t;
}

/** 用下一段开始时间推导时长；最后一段与空档用中位时长兜底。 */
function tn_camera_durations(array $segs): array
{
    $n = count($segs);
    if ($n === 0) {
        return $segs;
    }
    $gaps = [];
    for ($i = 0; $i < $n - 1; $i++) {
        $g = $segs[$i + 1]['s'] - $segs[$i]['s'];
        if ($g > 0 && $g <= TN_CAMERA_MAX_GAP) {
            $gaps[] = $g;
        }
    }
    sort($gaps);
    $median = $gaps ? $gaps[intdiv(count($gaps), 2)] : 60;
    for ($i = 0; $i < $n; $i++) {
        $d = $median;
        if (isset($segs[$i]['e']) && $segs[$i]['e'] > $segs[$i]['s']) {
            // 文件名里自带结束时间，最准
            $d = min(7200, $segs[$i]['e'] - $segs[$i]['s']);
        } elseif ($i < $n - 1) {
            $g = $segs[$i + 1]['s'] - $segs[$i]['s'];
            if ($g > 0 && $g <= TN_CAMERA_MAX_GAP) {
                $d = $g;
            }
        }
        $segs[$i]['d'] = $d;
    }
    return $segs;
}

/**
 * 摄像头时钟偏差：正在写入的片段，其文件 mtime 与「文件名时间 + 时长」之差
 * 就是 RTC 偏差。只取最近 15 分钟内写过的片段，避免把外部拷入的旧录像
 * 误判成时钟问题。
 */
function tn_camera_skew(array $segs): int
{
    $now = time();
    $samples = [];
    foreach ($segs as $s) {
        $m = (int)($s['m'] ?? 0);
        if ($m > 0 && $now - $m < TN_CAMERA_LIVE_WINDOW) {
            $samples[] = $m - ($s['s'] + $s['d']);
        }
    }
    if (!$samples) {
        return 0;
    }
    sort($samples);
    return (int)$samples[intdiv(count($samples), 2)];
}

/* ------------------------------------------------------------------ *
 * 某天的片段（按需读取，只加载这一天）
 * ------------------------------------------------------------------ */

function tn_camera_day_segments(array $cameras, array $dirs, ?string $only, string $date): array
{
    $out = [];
    foreach ($cameras as $id => $cam) {
        if ($only !== null && $only !== '' && $only !== $id) {
            continue;
        }
        if (!isset($cam['days'][$date])) {
            continue;
        }
        foreach ($dirs as $path => $info) {
            if (($info['cam'] ?? '') !== $id || ($info['date'] ?? '') !== $date) {
                continue;
            }
            $raw = @file_get_contents(tn_camera_dir_file($path));
            $segs = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($segs)) {
                continue;
            }
            foreach ($segs as $s) {
                if (($s['day'] ?? '') !== $date) {
                    continue;
                }
                $out[] = [
                    'cam' => $id,
                    'name' => tn_camera_name($id),
                    'path' => $s['p'],
                    'file' => $s['n'],
                    'start' => $s['s'],
                    'dur' => $s['d'],
                    'size' => $s['z'],
                    'm' => (int)($s['m'] ?? 0),
                    'live' => false,
                ];
            }
        }
    }
    usort($out, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);

    // 索引里的 size/mtime 是按目录 mtime 缓存的，正在写的那个文件只是「追加」，
    // 目录 mtime 不变，所以大小会一直是旧值。这里对每个机位最后一段补一次 stat。
    // 只有「最后一段 + 3 分钟内还在写」才算录制中：补传积压时会连着写很多旧片段。
    $now = time();
    $lastIdx = [];
    foreach ($out as $i => $row) {
        $lastIdx[$row['cam']] = $i;
    }
    foreach ($lastIdx as $i) {
        $f = $out[$i]['path'];
        clearstatcache(true, $f);
        $sz = @filesize($f);
        if ($sz !== false && $sz > 0) {
            $out[$i]['size'] = (int)$sz;
        }
        $mt = @filemtime($f);
        if ($mt !== false) {
            $out[$i]['m'] = (int)$mt;
        }
        if (($now - (int)($out[$i]['m'] ?? 0)) < 180) {
            $out[$i]['live'] = true;
        }
    }

    foreach ($out as $i => &$row) {
        $row['i'] = $i;
        $row['hhmm'] = date('H:i:s', $row['start']);
        // url/thumb 由前端从 path 拼，每段省掉 ~200 字节
        unset($row['m'], $row['url'], $row['thumb']);
    }
    unset($row);
    return $out;
}

/**
 * 某一天的签名：目录 mtime/段数/字节数。只要这些没变，片段列表就一定没变，
 * 可以用它做 ETag，让 30 秒一次的自动刷新直接吃 304。
 */
function tn_camera_day_signature(array $dirs, ?string $only, string $date): string
{
    $parts = [$only ?? '', $date];
    foreach ($dirs as $path => $info) {
        if ($only !== null && $only !== '' && ($info['cam'] ?? '') !== $only) {
            continue;
        }
        if (($info['date'] ?? '') !== $date) {
            continue;
        }
        $parts[] = $path . ':' . ($info['mtime'] ?? 0) . ':' . ($info['count'] ?? 0) . ':' . ($info['bytes'] ?? 0);
    }
    return md5(implode('|', $parts));
}

function tn_camera_stream_url(string $path): string
{
    return 'api.php?action=camera.stream&path=' . rawurlencode($path);
}

function tn_camera_thumb_url(string $path): string
{
    return 'api.php?action=camera.thumb&path=' . rawurlencode($path);
}

/* ------------------------------------------------------------------ *
 * 安全 / 封面 / 删除
 * ------------------------------------------------------------------ */

/** 把用户传来的路径限制在监控根目录内，符号链接逃逸会被拒绝。 */
function tn_camera_guard(string $path): string
{
    $real = realpath($path);
    if ($real === false) {
        throw new RuntimeException('路径不存在');
    }
    foreach (tn_camera_roots() as $r) {
        $base = realpath($r['base']);
        if ($base === false) {
            continue;
        }
        if ($real === $base || str_starts_with($real, $base . '/')) {
            return $real;
        }
    }
    throw new RuntimeException('路径不在监控目录内');
}

function tn_camera_thumb_file(string $path): string
{
    return tn_camera_cache_dir() . '/thumbs/' . md5($path) . '.jpg';
}

function tn_camera_thumb_make(string $path): ?string
{
    $dir = tn_camera_cache_dir() . '/thumbs';
    @mkdir($dir, 0777, true);
    $out = tn_camera_thumb_file($path);
    if (is_file($out) && (int)@filemtime($out) >= (int)@filemtime($path)) {
        return $out;
    }
    $ff = tn_video_ffmpeg();
    if ($ff === null) {
        return null;
    }
    [$rc] = tn_video_exec([
        $ff, '-hide_banner', '-loglevel', 'error', '-ss', '1', '-i', $path,
        '-frames:v', '1', '-vf', 'scale=320:-2', '-q:v', '6', '-y', $out,
    ], 30);
    return ($rc === 0 && is_file($out) && (int)@filesize($out) > 0) ? $out : null;
}

function tn_camera_serve_thumb(string $path): void
{
    $file = tn_camera_thumb_make($path);
    if ($file === null) {
        http_response_code(404);
        header('Content-Type: image/svg+xml');
        echo '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="180"><rect width="320" height="180" fill="#131d30"/></svg>';
        exit;
    }
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . (string)@filesize($file));
    header('Cache-Control: public, max-age=86400');
    @readfile($file);
    exit;
}

/** 递归删除（仅限监控根目录内）。 */
function tn_camera_rm_rf(string $path): int
{
    $real = tn_camera_guard($path);
    if (is_link($real) || is_file($real)) {
        return @unlink($real) ? 1 : 0;
    }
    $removed = 0;
    foreach (@scandir($real) ?: [] as $it) {
        if ($it === '.' || $it === '..') {
            continue;
        }
        $child = $real . '/' . $it;
        $removed += (is_dir($child) && !is_link($child)) ? tn_camera_rm_rf($child) : (@unlink($child) ? 1 : 0);
    }
    @rmdir($real);
    return $removed;
}

/* ------------------------------------------------------------------ *
 * 两轨播放：开发机在线则转码，离线则直出原始 HEVC
 * ------------------------------------------------------------------ */

const TN_TC_HOST = '192.168.31.197';
const TN_TC_PORT = 8091;

/** 转码服务是否在线（结果缓存 10 秒，避免每次播放都探测）。 */
function tn_camera_transcoder_up(): bool
{
    $f = tn_camera_cache_dir() . '/tc_health';
    if (is_file($f) && (time() - (int)@filemtime($f)) < 10) {
        return trim((string)@file_get_contents($f)) === '1';
    }
    $ctx = stream_context_create(['http' => ['timeout' => 1.5, 'ignore_errors' => true, 'method' => 'GET']]);
    $raw = @file_get_contents('http://' . TN_TC_HOST . ':' . TN_TC_PORT . '/health', false, $ctx);
    $up = is_string($raw) && str_contains($raw, '"ok": true');
    @file_put_contents($f, $up ? '1' : '0');
    return $up;
}

function tn_camera_relay_transcode(string $path, int $quality, int $offset): bool
{
    $fp = @fsockopen(TN_TC_HOST, TN_TC_PORT, $errno, $errstr, 2.0);
    if (!$fp) {
        return false;
    }
    stream_set_timeout($fp, 60);
    $qs = http_build_query(['path' => $path, 'q' => $quality, 't' => $offset]);
    $req = "GET /tc?{$qs} HTTP/1.0\r\nHost: " . TN_TC_HOST . ':' . TN_TC_PORT . "\r\nConnection: close\r\n\r\n";
    if (@fwrite($fp, $req) === false) {
        @fclose($fp);
        return false;
    }
    $line = @fgets($fp, 512);
    if (!is_string($line) || !str_contains($line, ' 200 ')) {
        @fclose($fp);
        return false;
    }
    while (($h = @fgets($fp, 1024)) !== false) {
        if (rtrim($h) === '') {
            break;
        }
    }
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    @set_time_limit(0);
    if (!headers_sent()) {
        header('Content-Type: video/mp4');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    $sent = 0;
    while (!feof($fp)) {
        $buf = @fread($fp, 65536);
        if ($buf === false || $buf === '') {
            break;
        }
        echo $buf;
        $sent += strlen($buf);
        @flush();
        if (connection_aborted()) {
            break;
        }
    }
    @fclose($fp);
    // 一个字节都没拿到（比如源端 ffmpeg 立刻失败），交回调用方去直出原文件
    return $sent > 0;
}
