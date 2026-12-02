<?php
/**
 * TankNAS console - shared bootstrap: auth, config, helpers, routing utilities.
 * Runs inside Unraid's PHP-FPM (root) behind nginx + auth_request.
 */
declare(strict_types=1);

const TN_VERSION = '1.7.0';
const TN_FLASH = '/boot/config/plugins/tanknas';
const TN_TMP = '/var/tmp/tanknas';
const TN_LOG = '/var/log/tanknas';
const TN_STATE = '/var/local/emhttp';
const TN_APP = __DIR__ . '/..';

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
@ini_set('error_log', TN_LOG . '/php-errors.log');
@mkdir(TN_LOG, 0777, true);
@mkdir(TN_TMP, 0777, true);
foreach (['jobs', 'thumbs', 'zips', 'uploads', 'logs', 'smart', 'cache', 'devices'] as $sub) {
    @mkdir(TN_TMP . '/' . $sub, 0777, true);
}

date_default_timezone_set(tn_timezone());

$GLOBALS['tn_user'] = null;
$GLOBALS['tn_logged'] = false;
$GLOBALS['tn_csrf'] = '';
$GLOBALS['tn_cfg'] = null;

if (PHP_SAPI !== 'cli') {
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    if (isset($_SESSION['unraid_user'])) {
        $GLOBALS['tn_user'] = (string)$_SESSION['unraid_user'];
    }
    $GLOBALS['tn_logged'] = isset($_SESSION['unraid_login']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $var = tn_ini(TN_STATE . '/var.ini');
    $GLOBALS['tn_csrf'] = (string)($var['csrf_token'] ?? '');
}

set_exception_handler(function (Throwable $e): void {
    error_log('[tanknas] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    tn_json(['ok' => false, 'error' => ['code' => 'exception', 'message' => $e->getMessage()]], 500);
});

function tn_timezone(): string
{
    $tz = 'Asia/Shanghai';
    $var = @parse_ini_file(TN_STATE . '/var.ini', false, INI_SCANNER_RAW);
    if (is_array($var) && !empty($var['timeZone']) && in_array($var['timeZone'], timezone_identifiers_list(), true)) {
        $tz = $var['timeZone'];
    }
    return $tz;
}

/** 让某个响应可以走浏览器缓存（配合 ETag 实现 304）。 */
function tn_cache_control(string $value): void
{
    $GLOBALS['tn_cache_control'] = $value;
}

function tn_json(array $payload, int $status = 200): void
{
    $body = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: ' . ($GLOBALS['tn_cache_control'] ?? 'no-store, no-cache, must-revalidate'));
        header('X-Content-Type-Options: nosniff');
        header('Vary: Accept-Encoding');
        // 大响应（监控片段列表这类）压缩后能小一个数量级
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''));
        if (strlen($body) > 1024 && str_contains($accept, 'gzip') && function_exists('gzencode')) {
            $gz = gzencode($body, 6);
            if ($gz !== false) {
                header('Content-Encoding: gzip');
                $body = $gz;
            }
        }
    }
    echo $body;
    exit;
}

function tn_ok($data = null): void
{
    tn_json(['ok' => true, 'data' => $data]);
}

function tn_fail(int $http, string $code, string $message, array $extra = []): void
{
    tn_json(['ok' => false, 'error' => array_merge(['code' => $code, 'message' => $message], $extra)], $http);
}

function tn_param(string $key, $default = null)
{
    if (array_key_exists($key, $_POST)) {
        return $_POST[$key];
    }
    if (array_key_exists($key, $_GET)) {
        return $_GET[$key];
    }
    return $default;
}

function tn_is_local(): bool
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return $ip === '127.0.0.1' || $ip === '::1';
}

function tn_user(): ?string
{
    if ($GLOBALS['tn_logged'] && $GLOBALS['tn_user'] !== null) {
        return (string)$GLOBALS['tn_user'];
    }
    if (tn_is_local()) {
        return 'root';
    }
    return null;
}

function tn_is_root(): bool
{
    $u = tn_user();
    return $u !== null && ($u === 'root' || tn_is_local());
}

function tn_require_auth(): void
{
    if (tn_user() === null) {
        tn_fail(401, 'unauthorized', '登录已过期，请重新登录 Unraid');
    }
}

function tn_require_root(): void
{
    tn_require_auth();
    if (!tn_is_root()) {
        tn_fail(403, 'forbidden', '只有 root 可以执行此操作');
    }
}

function tn_require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        tn_fail(405, 'method_not_allowed', '需要 POST 请求');
    }
}

function tn_check_origin(): void
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return;
    }
    $o = parse_url($origin);
    if (!is_array($o) || empty($o['host'])) {
        tn_fail(403, 'bad_origin', '来源校验失败');
    }
    $port = isset($o['port']) ? ':' . $o['port'] : '';
    if (strcasecmp($o['host'] . $port, $host) !== 0) {
        // allow default ports to be implicit
        $hostOnly = preg_replace('/:(80|443)$/', '', $host);
        if (strcasecmp($o['host'], $hostOnly) !== 0) {
            tn_fail(403, 'bad_origin', '跨站请求被拒绝');
        }
    }
}

function tn_csrf(): string
{
    return (string)$GLOBALS['tn_csrf'];
}

function tn_client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
}

/** Parse an ini file (Unraid state files) with caching. */
function tn_ini(string $path): array
{
    static $cache = [];
    $key = $path . ':' . (string)@filemtime($path);
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    if (!is_file($path)) {
        return [];
    }
    $data = @parse_ini_file($path, true, INI_SCANNER_RAW);
    if (!is_array($data)) {
        $data = [];
    }
    $cache = [$key => $data]; // keep the cache tiny (state files change often)
    return $data;
}

function tn_section_map(array $ini): array
{
    $out = [];
    foreach ($ini as $k => $v) {
        $out[trim((string)$k, "\"'")] = $v;
    }
    return $out;
}

function tn_var(): array
{
    return tn_ini(TN_STATE . '/var.ini');
}

function tn_default_config(): array
{
    return [
        'version' => 1,
        'tailscale' => ['enabled' => false, 'hostname' => 'tanknas', 'authkey' => ''],
        'files' => ['chunk_size' => 8388608, 'thumb_cache_mb' => 500, 'show_hidden_default' => false],
        'share_sizes' => ['auto_daily' => true],
        'downloads' => ['ttl_hours' => 24, 'max_gb' => 20],
        'media' => [
            'enabled' => true,
            'roots' => ['/mnt/user'],
            'exclude' => ['appdata', 'system', 'domains', 'isos', '#recycle', '@eaDir', 'System Volume Information'],
            'cache_dir' => '/mnt/cache/.tanknas-media',
            'cache_cap_gb' => 20,
            'pregen_concurrency' => 1,
            'video_posters' => true,
        ],
        'devices' => [
            'enabled' => true,
            'watch_interval' => 20,
            'vnc' => [
                'enabled' => true,
                'port' => 6080,
            ],
        ],
    ];
}

function tn_config(): array
{
    if ($GLOBALS['tn_cfg'] !== null) {
        return $GLOBALS['tn_cfg'];
    }
    $default = tn_default_config();
    $path = TN_FLASH . '/config.json';
    $raw = @file_get_contents($path);
    $cfg = [];
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $cfg = $decoded;
        }
    }
    $cfg = array_replace_recursive($default, $cfg);
    $GLOBALS['tn_cfg'] = $cfg;
    return $cfg;
}

function tn_config_save(array $cfg): bool
{
    $path = TN_FLASH . '/config.json';
    $tmp = $path . '.tmp';
    $json = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $ok = @file_put_contents($tmp, $json . "\n", LOCK_EX);
    if ($ok === false) {
        return false;
    }
    @chmod($tmp, 0600);
    return @rename($tmp, $path);
}

function tn_shell_quote(string $s): string
{
    // escapeshellarg() strips non-ASCII bytes under the POSIX locale used by
    // Unraid, which breaks Chinese/emoji media paths. Single-quote escaping is
    // byte-safe for UTF-8.
    return "'" . str_replace("'", "'\\''", $s) . "'";
}

function tn_cmd(array $argv, int $timeout = 15): array
{
    $cmd = 'timeout ' . $timeout . 's ' . implode(' ', array_map('tn_shell_quote', $argv));
    $out = [];
    $rc = 0;
    @exec($cmd . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
}

function tn_cmd_ok(array $argv, int $timeout = 15): ?string
{
    [$rc, $out] = tn_cmd($argv, $timeout);
    return $rc === 0 ? $out : null;
}

function tn_ini_bytes(string $val): int
{
    $val = trim($val);
    if ($val === '') {
        return 0;
    }
    $unit = strtolower(substr($val, -1));
    $num = (float)$val;
    switch ($unit) {
        case 'g':
            $num *= 1024;
        // no break
        case 'm':
            $num *= 1024;
        // no break
        case 'k':
            $num *= 1024;
    }
    return (int)$num;
}

function tn_chunk_size(): int
{
    $upload = tn_ini_bytes((string)ini_get('upload_max_filesize'));
    $post = tn_ini_bytes((string)ini_get('post_max_size'));
    $limit = min($upload > 0 ? $upload : 2 * 1024 * 1024, $post > 0 ? $post : 8 * 1024 * 1024);
    // PHP/Nginx hard cap: leave headroom for multipart overhead, at most 8 MiB.
    $cap = min(8 * 1024 * 1024, max(1048576, (int)floor($limit / 2)));
    // Honor the user's configured desired chunk size (Settings → 通用 → 上传分片).
    $desired = (int)(tn_config()['files']['chunk_size'] ?? 8388608);
    $desired = max(1048576, min(8388608, $desired));
    return min($desired, $cap);
}

function tn_log(string $msg): void
{
    $line = date('c') . ' ' . $msg . "\n";
    @file_put_contents(TN_LOG . '/tanknas.log', $line, FILE_APPEND | LOCK_EX);
}

function tn_audit(string $action, array $params = [], bool $ok = true, string $note = ''): void
{
    $safe = [];
    foreach ($params as $k => $v) {
        if (is_string($v) && mb_strlen($v) > 500) {
            $v = mb_substr($v, 0, 500) . '…';
        }
        $safe[$k] = $v;
    }
    $entry = [
        'ts' => date('c'),
        'user' => tn_user() ?? 'unknown',
        'ip' => tn_client_ip(),
        'action' => $action,
        'ok' => $ok,
        'params' => $safe,
        'note' => $note,
    ];
    $file = TN_LOG . '/audit.log';
    if (is_file($file) && filesize($file) > 2 * 1024 * 1024) {
        @rename($file, $file . '.1');
    }
    @file_put_contents($file, json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

function tn_random_id(int $len = 16): string
{
    return bin2hex(random_bytes($len));
}

function tn_safe_name(string $name): string
{
    $name = trim($name);
    $name = str_replace(["\0", '/', '\\'], '_', $name);
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    if ($name === '' || $name === '.' || $name === '..') {
        tn_fail(400, 'bad_name', '文件名无效');
    }
    if (mb_strlen($name) > 240) {
        tn_fail(400, 'bad_name', '文件名过长');
    }
    return $name;
}

function tn_bytes_human(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = 0;
    $v = (float)$bytes;
    while ($v >= 1024 && $i < count($units) - 1) {
        $v /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)(int)$v : number_format($v, 1)) . ' ' . $units[$i];
}

function tn_owner(int $uid, int $gid): array
{
    $u = @posix_getpwuid($uid);
    $g = @posix_getgrgid($gid);
    return [
        'uid' => $uid,
        'gid' => $gid,
        'user' => $u['name'] ?? (string)$uid,
        'group' => $g['name'] ?? (string)$gid,
    ];
}

function tn_default_owner(string $path): void
{
    // Match Unraid's typical share ownership so SMB users can access files.
    @chown($path, 99);
    @chgrp($path, 100);
}

function tn_write_json(string $path, array $data): bool
{
    $tmp = $path . '.' . tn_random_id(4) . '.tmp';
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        return false;
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function tn_read_json(string $path): ?array
{
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/**
 * Shared-locked read for files rewritten in place under LOCK_EX (e.g. job state).
 * Pairs with the writer's exclusive lock so a reader never sees a truncated file.
 */
function tn_read_json_shared(string $path): ?array
{
    $fp = @fopen($path, 'rb');
    if ($fp === false) {
        return null;
    }
    $raw = '';
    try {
        @flock($fp, LOCK_SH);
        $raw = (string)stream_get_contents($fp);
    } finally {
        @flock($fp, LOCK_UN);
        fclose($fp);
    }
    if ($raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function tn_version(): string
{
    return TN_VERSION;
}

function tn_disk_list(): array
{
    $disks = tn_ini(TN_STATE . '/disks.ini');
    $out = [];
    foreach ($disks as $key => $d) {
        if (!is_array($d) || empty($d['device'])) {
            continue;
        }
        $type = (string)($d['type'] ?? '');
        if (!in_array($type, ['Parity', 'Data', 'Cache', 'Flash'], true)) {
            continue;
        }
        if (str_starts_with((string)($d['status'] ?? ''), 'DISK_NP')) {
            continue;
        }
        if ($type === 'Flash') {
            continue;
        }
        $sizeKb = (int)($d['fsSize'] ?? $d['size'] ?? 0);
        $usedKb = (int)($d['fsUsed'] ?? 0);
        $freeKb = (int)($d['fsFree'] ?? 0);
        if ($sizeKb <= 0) {
            $sizeKb = (int)($d['size'] ?? 0);
        }
        $out[] = [
            'name' => (string)($d['name'] ?? $key),
            'device' => (string)($d['device'] ?? ''),
            'id' => (string)($d['id'] ?? ''),
            'type' => $type,
            'transport' => (string)($d['transport'] ?? ''),
            'size' => $sizeKb * 1024,
            'size_kb' => $sizeKb,
            'used' => $usedKb * 1024,
            'free' => $freeKb * 1024,
            'used_pct' => $sizeKb > 0 ? round(($usedKb / $sizeKb) * 100, 1) : 0,
            'status' => (string)($d['status'] ?? ''),
            'fs_type' => (string)($d['fsType'] ?? ''),
            'fs_status' => (string)($d['fsStatus'] ?? ''),
            'temp' => is_numeric($d['temp'] ?? null) ? (int)$d['temp'] : null,
            'rotational' => (string)($d['rotational'] ?? '') === '1',
            'spundown' => (string)($d['spundown'] ?? '0') === '1',
            'num_reads' => (int)($d['numReads'] ?? 0),
            'num_writes' => (int)($d['numWrites'] ?? 0),
            'num_errors' => (int)($d['numErrors'] ?? 0),
            'color' => (string)($d['color'] ?? ''),
            'comment' => (string)($d['comment'] ?? ''),
            'format' => (string)($d['format'] ?? ''),
        ];
    }
    return $out;
}

function tn_array_state(): array
{
    $v = tn_var();
    $disks = tn_disk_list();
    $data = array_values(array_filter($disks, fn($d) => $d['type'] === 'Data'));
    $cache = array_values(array_filter($disks, fn($d) => $d['type'] === 'Cache'));
    $parity = array_values(array_filter($disks, fn($d) => $d['type'] === 'Parity'));
    $sum = fn(array $list, string $k) => array_sum(array_map(fn($d) => (int)$d[$k], $list));
    $resyncTotal = (int)($v['mdResyncSize'] ?? 0);
    $resyncPos = (int)($v['mdResyncPos'] ?? 0);
    return [
        'md_state' => (string)($v['mdState'] ?? 'STOPPED'),
        'fs_state' => (string)($v['fsState'] ?? 'Stopped'),
        'started' => (string)($v['mdState'] ?? '') === 'STARTED',
        'num_disks' => (int)($v['mdNumDisks'] ?? count($data)),
        'num_data' => count($data),
        'num_parity' => count($parity),
        'has_parity' => count($parity) > 0,
        'total' => $sum($data, 'size'),
        'used' => $sum($data, 'used'),
        'free' => $sum($data, 'free'),
        'used_pct' => $sum($data, 'size') > 0 ? round(($sum($data, 'used') / max(1, $sum($data, 'size'))) * 100, 1) : 0,
        'cache_total' => $sum($cache, 'size'),
        'cache_used' => $sum($cache, 'used'),
        'cache_free' => $sum($cache, 'free'),
        'cache_used_pct' => $sum($cache, 'size') > 0 ? round(($sum($cache, 'used') / max(1, $sum($cache, 'size'))) * 100, 1) : 0,
        'resync' => (string)($v['mdResync'] ?? '0') === '1',
        'resync_pos' => $resyncPos,
        'resync_size' => $resyncTotal,
        'resync_pct' => $resyncTotal > 0 ? round(($resyncPos / $resyncTotal) * 100, 1) : 0,
        'resync_action' => (string)($v['mdResyncAction'] ?? ''),
    ];
}
