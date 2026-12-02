<?php
/**
 * 网盘备份管理：配置读写、状态、手动运行、日志、远端浏览。
 * 复用既有 cloud-backup.sh（rclone → OpenList WebDAV → 百度/夸克）。
 */
declare(strict_types=1);

require_once __DIR__ . '/jobs.php';

function tn_cloud_conf_path(): string { return TN_FLASH . '/cloud-backup.conf'; }
function tn_cloud_script(): string { return TN_FLASH . '/scripts/cloud-backup.sh'; }
function tn_cloud_log_path(): string { return TN_LOG . '/cloud-backup.log'; }
function tn_cloud_status_path(): string { return TN_LOG . '/cloud-backup.status.json'; }
function tn_cloud_rclone(): string { return '/usr/local/bin/rclone'; }
function tn_cloud_rclone_conf(): string { return TN_FLASH . '/rclone.conf'; }

function tn_cloud_conf_defaults(): array
{
    return [
        'enabled' => false,
        'remote' => 'openlist:baidu/照片备份',
        'transfers' => 4,
        'checkers' => 8,
        'bwlimit' => '',
        'include' => 'jpg jpeg png heic heif dng nef cr2 arw raf tif tiff bmp webp',
        'sources' => [],
    ];
}

/** Parse the bash conf into structured values (tolerant of quotes/comments). */
function tn_cloud_conf_read(): array
{
    $d = tn_cloud_conf_defaults();
    $raw = @file_get_contents(tn_cloud_conf_path());
    if (!is_string($raw) || $raw === '') {
        return $d;
    }
    $get = function (string $key) use ($raw): ?string {
        if (preg_match('/^' . $key . '=(.*)$/m', $raw, $m)) {
            $v = trim($m[1]);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                $v = substr($v, 1, -1);
            }
            return $v;
        }
        return null;
    };
    $v = $get('ENABLED'); if ($v !== null) $d['enabled'] = ($v === '1');
    $v = $get('REMOTE'); if ($v !== null) $d['remote'] = $v;
    $v = $get('TRANSFERS'); if ($v !== null && ctype_digit($v)) $d['transfers'] = (int)$v;
    $v = $get('CHECKERS'); if ($v !== null && ctype_digit($v)) $d['checkers'] = (int)$v;
    $v = $get('BWLIMIT'); if ($v !== null) $d['bwlimit'] = $v;
    $v = $get('INCLUDE'); if ($v !== null) $d['include'] = $v;
    if (preg_match('/SOURCES=\((.*?)\)/s', $raw, $m)) {
        preg_match_all('/"([^"]*)"|\'([^\']*)\'/', $m[1], $mm, PREG_SET_ORDER);
        $src = [];
        foreach ($mm as $set) {
            $s = trim($set[1] !== '' ? $set[1] : ($set[2] ?? ''));
            if ($s !== '') $src[] = $s;
        }
        $d['sources'] = $src;
    }
    return $d;
}

/** Regenerate the bash conf from structured values (atomic write, 0600). */
function tn_cloud_conf_write(array $c): bool
{
    $enabled = !empty($c['enabled']) ? 1 : 0;
    $remote = trim((string)($c['remote'] ?? ''));
    $transfers = max(1, min(16, (int)($c['transfers'] ?? 4)));
    $checkers = max(1, min(32, (int)($c['checkers'] ?? 8)));
    $bwlimit = trim((string)($c['bwlimit'] ?? ''));
    $include = trim(preg_replace('/[^a-z0-9 ]/', '', strtolower((string)($c['include'] ?? ''))));
    $sources = [];
    foreach ((array)($c['sources'] ?? []) as $s) {
        $s = trim((string)$s);
        if ($s !== '' && $s[0] === '/') $sources[] = $s;
    }
    $q = fn(string $s): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    $lines = [
        '# TankNAS 网盘备份配置（bash 语法）。由控制台「网盘备份」页管理，也可手动编辑。',
        '# 手动跑：bash /boot/config/plugins/tanknas/scripts/cloud-backup.sh',
        '# 日志：/var/log/tanknas/cloud-backup.log   状态：/var/log/tanknas/cloud-backup.status.json',
        '',
        'ENABLED=' . $enabled,
        '# OpenList 里的目标路径：<存储挂载点>/<备份目录>',
        'REMOTE=' . $q($remote),
        '',
        'TRANSFERS=' . $transfers,
        'CHECKERS=' . $checkers,
        '# 限速，例如 "8M"；留空不限',
        'BWLIMIT=' . $q($bwlimit),
        '# 只备份这些扩展名（空格分隔）',
        'INCLUDE=' . $q($include),
        '',
        '# 备份源目录；远端会按目录名各建一个子目录',
        'SOURCES=(',
    ];
    foreach ($sources as $s) {
        $lines[] = '  ' . $q($s);
    }
    $lines[] = ')';
    $lines[] = '';
    $tmp = tn_cloud_conf_path() . '.tmp';
    if (@file_put_contents($tmp, implode("\n", $lines), LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    return @rename($tmp, tn_cloud_conf_path());
}

/** Find an in-flight cloud_backup job, if any. */
function tn_cloud_running_job(): ?array
{
    foreach (tn_job_list(60) as $j) {
        if (($j['type'] ?? '') === 'cloud_backup' && in_array($j['status'] ?? '', ['queued', 'running'], true)) {
            return $j;
        }
    }
    return null;
}

function tn_cloud_openlist_up(): bool
{
    $ctx = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
    $r = @file_get_contents('http://127.0.0.1:5244/', false, $ctx);
    return is_string($r);
}

/* -------------------- actions -------------------- */

function tn_action_cloud_status(): array
{
    return [
        'conf' => tn_cloud_conf_read(),
        'status' => tn_read_json(tn_cloud_status_path()) ?? [],
        'rclone' => is_file(tn_cloud_rclone()),
        'openlist' => tn_cloud_openlist_up(),
        'script' => is_file(tn_cloud_script()),
        'running' => tn_cloud_running_job(),
        'cron' => '20 4 * * *',
        'log_exists' => is_file(tn_cloud_log_path()),
    ];
}

function tn_action_cloud_config_save(): array
{
    $in = tn_cloud_conf_read();
    $en = tn_param('enabled', null);
    if ($en !== null) $in['enabled'] = ((string)$en === '1');
    foreach (['remote', 'bwlimit', 'include'] as $k) {
        $v = tn_param($k, null);
        if ($v !== null) $in[$k] = (string)$v;
    }
    foreach (['transfers', 'checkers'] as $k) {
        $v = tn_param($k, null);
        if ($v !== null) $in[$k] = (int)$v;
    }
    $src = tn_param('sources', null);
    if ($src !== null) {
        $arr = json_decode((string)$src, true);
        if (is_array($arr)) $in['sources'] = $arr;
    }
    if (!preg_match('#^[a-z0-9]+:.+#i', $in['remote'])) {
        throw new RuntimeException('远端格式应为 remote:path，例如 openlist:baidu/照片备份');
    }
    if (!tn_cloud_conf_write($in)) {
        throw new RuntimeException('保存配置失败（闪存不可写？）');
    }
    tn_audit('cloud.config.save', ['enabled' => $in['enabled'], 'remote' => $in['remote'], 'sources' => count($in['sources'])]);
    return ['conf' => tn_cloud_conf_read()];
}

function tn_action_cloud_run(): array
{
    $conf = tn_cloud_conf_read();
    if (!$conf['sources']) {
        throw new RuntimeException('未配置备份源 SOURCES');
    }
    if (!is_file(tn_cloud_rclone())) {
        throw new RuntimeException('rclone 不存在，请先运行 cloud-setup.sh');
    }
    if (tn_cloud_running_job() !== null) {
        throw new RuntimeException('已有备份任务在运行');
    }
    $job = tn_job_new('cloud_backup', '网盘备份 → ' . $conf['remote'], ['remote' => $conf['remote']]);
    return ['job' => $job];
}

function tn_action_cloud_log(): array
{
    $path = tn_cloud_log_path();
    if (!is_file($path)) {
        return ['lines' => [], 'exists' => false, 'size' => 0];
    }
    $lines = max(10, min(2000, (int)tn_param('lines', 200)));
    [$rc, $out] = tn_cmd(['tail', '-n', (string)$lines, $path], 15);
    return ['lines' => explode("\n", $out), 'exists' => true, 'size' => (int)@filesize($path)];
}

function tn_action_cloud_remote(): array
{
    $conf = tn_cloud_conf_read();
    $remote = $conf['remote'];
    $root = explode('/', $remote)[0];
    $target = (string)tn_param('path', '');
    if ($target === '' || !str_starts_with($target, $root)) {
        $target = $remote;
    }
    [$rc, $out] = tn_cmd([tn_cloud_rclone(), '--config', tn_cloud_rclone_conf(), 'lsd', $target], 30);
    $dirs = [];
    if ($rc === 0) {
        foreach (explode("\n", trim($out)) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (preg_match('/^-?\d+\s+\S+\s+\S+\s+-?\d+\s+(.*)$/', $line, $m)) {
                $dirs[] = trim($m[1]);
            } else {
                $dirs[] = $line;
            }
        }
    }
    return ['ok' => $rc === 0, 'target' => $target, 'dirs' => $dirs, 'error' => $rc !== 0 ? trim($out) : ''];
}