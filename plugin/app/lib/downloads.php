<?php
/**
 * 下载中心：ZIP 打包任务注册表（TN_TMP/downloads.json）。
 *
 * - 所有写操作走 tn_dl_update()：flock(LOCK_EX) 原子读改写，文件权限 0600；
 * - 活动条目状态由 job 实时合并（tn_dl_sync），只有终态才落注册表；
 * - 清理（tn_dl_reap）：TTL、文件丢失、缓存容量上限；
 * - 结果文件校验（tn_dl_result_file）与旧 jobs.download 共用同一段逻辑。
 */
declare(strict_types=1);

require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/files.php'; // tn_zip_path / tn_zip_dir (hard: avoid silent tmpfs fallback)

/* -------------------- 注册表读写 -------------------- */

function tn_dl_registry_path(): string
{
    return TN_TMP . '/downloads.json';
}

function tn_dl_blank(): array
{
    return ['version' => 1, 'entries' => [], 'meta' => ['last_reap' => 0]];
}

function tn_dl_decode(string $raw): array
{
    $data = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return tn_dl_blank();
    }
    $entries = [];
    foreach ((is_array($data['entries'] ?? null) ? $data['entries'] : []) as $id => $entry) {
        if (!is_string($id) || !tn_job_id_ok($id) || !is_array($entry)) {
            continue;
        }
        if (!isset($entry['id']) || !is_string($entry['id'])) {
            $entry['id'] = $id;
        }
        $entries[$id] = $entry;
    }
    $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
    return ['version' => 1, 'entries' => $entries, 'meta' => ['last_reap' => (int)($meta['last_reap'] ?? 0)]];
}

/** 读取注册表（共享锁；文件不存在返回空结构）。 */
function tn_dl_read(): array
{
    $path = tn_dl_registry_path();
    $fp = @fopen($path, 'rb');
    if ($fp === false) {
        return tn_dl_blank();
    }
    $raw = '';
    try {
        @flock($fp, LOCK_SH);
        $raw = (string)stream_get_contents($fp);
    } finally {
        @flock($fp, LOCK_UN);
        fclose($fp);
    }
    return tn_dl_decode($raw);
}

/**
 * 注册表原子读改写：回调拿到完整注册表（按引用），返回任意结果。
 * 持 LOCK_EX 期间完成读 + 改 + 写，避免 API / worker 并发丢更新。
 * 写失败或异常返回 null。
 */
function tn_dl_update(callable $mutator)
{
    $path = tn_dl_registry_path();
    $fp = @fopen($path, 'c+');
    if ($fp === false) {
        return null;
    }
    @chmod($path, 0600);
    $locked = false;
    $written = false;
    $result = null;
    try {
        if (!@flock($fp, LOCK_EX)) {
            return null;
        }
        $locked = true;
        $raw = stream_get_contents($fp);
        $reg = tn_dl_decode(is_string($raw) ? $raw : '');
        $result = $mutator($reg);
        $json = json_encode($reg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json !== false) {
            ftruncate($fp, 0);
            rewind($fp);
            if (fwrite($fp, $json) !== false) {
                fflush($fp);
                $written = true;
            }
        }
    } catch (Throwable $e) {
        error_log('[tanknas downloads] update: ' . $e->getMessage());
    } finally {
        if ($locked) {
            @flock($fp, LOCK_UN);
        }
        fclose($fp);
    }
    if ($written) {
        @chmod($path, 0600);
    }
    return $written ? $result : null;
}

/** 整体覆盖写注册表（调试/测试用；业务代码请走 tn_dl_update）。 */
function tn_dl_write(array $reg): bool
{
    if (!isset($reg['entries']) || !is_array($reg['entries'])) {
        return false;
    }
    $reg['version'] = 1;
    $reg['meta'] = is_array($reg['meta'] ?? null) ? $reg['meta'] : ['last_reap' => 0];
    return tn_dl_update(function (array &$current) use ($reg): bool {
        $current = $reg;
        return true;
    }) === true;
}

/* -------------------- 配置 / 路径 / 统计 -------------------- */

function tn_dl_config(): array
{
    $cfg = function_exists('tn_config') ? tn_config() : [];
    $dl = is_array($cfg['downloads'] ?? null) ? $cfg['downloads'] : [];
    return [
        'ttl_hours' => max(1, min(168, (int)($dl['ttl_hours'] ?? 24))),
        'max_gb' => max(1, min(200, (int)($dl['max_gb'] ?? 20))),
    ];
}

function tn_dl_ttl_seconds(): int
{
    return tn_dl_config()['ttl_hours'] * 3600;
}

function tn_dl_max_bytes(): int
{
    return tn_dl_config()['max_gb'] * 1024 * 1024 * 1024;
}

function tn_dl_zip_path_for(string $id): string
{
    if (function_exists('tn_zip_path')) {
        try {
            return tn_zip_path($id);
        } catch (Throwable $e) {
            // 缓存目录不可用时走临时目录
        }
    }
    return TN_TMP . '/zips/' . $id . '.zip';
}

/** 允许输出/删除的 ZIP 根目录（realpath）：缓存盘 zips 与 TN_TMP/zips。 */
function tn_dl_zip_roots(): array
{
    $dirs = [];
    if (function_exists('tn_zip_dir')) {
        try {
            $dirs[] = tn_zip_dir();
        } catch (Throwable $e) {
            // ignore
        }
    }
    $dirs[] = TN_TMP . '/zips';
    $roots = [];
    foreach ($dirs as $dir) {
        if (!is_string($dir) || $dir === '') {
            continue;
        }
        $real = realpath($dir);
        if ($real !== false && is_dir($real)) {
            $roots[$real] = true;
        }
    }
    return array_keys($roots);
}

/** 校验文件真实路径位于 ZIP 根目录内；返回 realpath 或 null。 */
function tn_dl_allowed_real(string $file): ?string
{
    if ($file === '' || !is_file($file)) {
        return null;
    }
    $real = realpath($file);
    if ($real === false) {
        return null;
    }
    foreach (tn_dl_zip_roots() as $root) {
        $prefix = rtrim($root, '/') . '/';
        if (str_starts_with($real, $prefix)) {
            return $real;
        }
    }
    return null;
}

function tn_dl_entry_available(array $entry): bool
{
    if ((string)($entry['status'] ?? '') !== 'done') {
        return false;
    }
    if (tn_dl_allowed_real((string)($entry['file'] ?? '')) !== null) {
        return true;
    }
    $id = (string)($entry['id'] ?? '');
    return $id !== '' && tn_dl_allowed_real(tn_dl_zip_path_for($id)) !== null;
}

/** 下载中心结果文件：[path, name]；不满足「done + 文件在 ZIP 根目录内」返回 null。 */
function tn_dl_entry_file(array $entry): ?array
{
    if ((string)($entry['status'] ?? '') !== 'done') {
        return null;
    }
    $real = tn_dl_allowed_real((string)($entry['file'] ?? ''));
    $id = (string)($entry['id'] ?? '');
    if ($real === null && $id !== '') {
        $real = tn_dl_allowed_real(tn_dl_zip_path_for($id));
    }
    if ($real === null) {
        return null;
    }
    return ['path' => $real, 'name' => tn_dl_download_name($entry)];
}

/** 旧 jobs.download 接口：只接受 done 的 zip job，返回 [path, name]。 */
function tn_dl_result_file(array $job): ?array
{
    if ((string)($job['type'] ?? '') !== 'zip' || (string)($job['status'] ?? '') !== 'done') {
        return null;
    }
    $result = is_array($job['result'] ?? null) ? $job['result'] : [];
    $id = (string)($job['id'] ?? '');
    $file = (string)($result['file'] ?? '');
    if ($file === '' && $id !== '' && tn_job_id_ok($id)) {
        $file = TN_TMP . '/zips/' . $id . '.zip';
    }
    $real = tn_dl_allowed_real($file);
    if ($real === null) {
        return null;
    }
    $name = trim((string)($result['download_name'] ?? ''));
    if ($name === '') {
        $name = trim((string)($job['title'] ?? ''));
        if ($name === '') {
            $name = 'TankNAS';
        }
        $name .= '.zip';
    }
    $name = (string)(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '_', $name) ?: 'TankNAS.zip');
    return ['path' => $real, 'name' => $name];
}

function tn_dl_download_name(array $entry): string
{
    $name = trim((string)($entry['name'] ?? ''));
    if ($name === '') {
        $id = (string)($entry['id'] ?? 'download');
        $name = 'TankNAS-' . $id . '.zip';
    }
    return (string)(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '_', $name) ?: 'TankNAS.zip');
}

function tn_dl_disk(): array
{
    $dir = TN_TMP . '/zips';
    if (function_exists('tn_zip_dir')) {
        try {
            $dir = tn_zip_dir();
        } catch (Throwable $e) {
            // ignore
        }
    }
    return [
        'free' => (int)@disk_free_space($dir),
        'total' => (int)@disk_total_space($dir),
    ];
}

/* -------------------- 查询 / 输出 -------------------- */

function tn_dl_all(): array
{
    $entries = array_values(tn_dl_read()['entries']);
    usort($entries, function (array $a, array $b): int {
        $ta = (int)($a['created'] ?? 0);
        $tb = (int)($b['created'] ?? 0);
        if ($ta !== $tb) {
            return $tb <=> $ta;
        }
        return strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? ''));
    });
    return $entries;
}

function tn_dl_entries(int $limit = 100): array
{
    $limit = max(1, min(200, $limit));
    return array_slice(tn_dl_all(), 0, $limit);
}

function tn_dl_get(string $id): ?array
{
    if (!tn_job_id_ok($id)) {
        return null;
    }
    $entry = tn_dl_read()['entries'][$id] ?? null;
    return is_array($entry) ? $entry : null;
}

/** 读取时附加计算字段：available / expires / age / job_status（活动项合并 job 进度）。 */
function tn_dl_out(array $entry): array
{
    $cfg = tn_dl_config();
    $ttl = $cfg['ttl_hours'] * 3600;
    $now = time();
    $out = array_merge([
        'id' => '',
        'kind' => 'files',
        'name' => '',
        'title' => '',
        'source' => '',
        'count' => null,
        'bytes' => null,
        'size' => 0,
        'status' => 'queued',
        'progress' => 0,
        'message' => '',
        'file' => '',
        'sig' => '',
        'auto' => 0,
        'params' => [],
        'created' => 0,
        'finished' => null,
        'expires' => null,
        'downloaded' => 0,
        'last_download' => null,
        'error' => null,
    ], $entry);
    $status = (string)($out['status'] ?? 'queued');
    $created = (int)($out['created'] ?? 0);
    $finished = $out['finished'] !== null ? (int)$out['finished'] : null;
    $out['created'] = $created;
    $out['finished'] = $finished;
    $out['size'] = (int)($out['size'] ?? 0);
    $out['progress'] = max(0, min(100, (int)($out['progress'] ?? 0)));
    $out['available'] = tn_dl_entry_available($out);
    $base = $finished ?? $created;
    if (($out['expires'] ?? null) === null && $base > 0) {
        $out['expires'] = $base + $ttl;
    }
    $out['age'] = $created > 0 ? max(0, $now - $created) : 0;
    $out['job_status'] = null;
    if ($status === 'queued' || $status === 'running') {
        $job = tn_job_read((string)($out['id'] ?? ''));
        if (is_array($job)) {
            $out['job_status'] = (string)($job['status'] ?? '');
            $out['progress'] = max(0, min(100, (int)($job['progress'] ?? $out['progress'])));
            $message = (string)($job['message'] ?? '');
            if ($message !== '') {
                $out['message'] = $message;
            }
            if ($out['job_status'] === 'running' && $out['status'] === 'queued') {
                $out['status'] = 'running';
            }
        } else {
            $out['job_status'] = 'missing';
        }
    }
    return $out;
}

function tn_dl_stats(array $entries): array
{
    $stats = ['count' => 0, 'total_bytes' => 0, 'active' => 0, 'done' => 0, 'available_bytes' => 0];
    foreach ($entries as $entry) {
        $stats['count']++;
        $size = (int)($entry['size'] ?? 0);
        $stats['total_bytes'] += $size;
        $status = (string)($entry['status'] ?? '');
        if ($status === 'queued' || $status === 'running') {
            $stats['active']++;
        } elseif ($status === 'done') {
            $stats['done']++;
            $available = array_key_exists('available', $entry) ? (bool)$entry['available'] : tn_dl_entry_available($entry);
            if ($available) {
                $stats['available_bytes'] += $size;
            }
        }
    }
    return $stats;
}

/** 复用时应返回给旧前端的 job shape（必须带 result.download_name）。 */
function tn_dl_job_for_entry(array $entry): array
{
    $id = (string)($entry['id'] ?? '');
    $job = tn_job_read($id);
    if (!is_array($job)) {
        $job = [
            'id' => $id,
            'type' => 'zip',
            'title' => (string)($entry['title'] ?? '打包下载'),
            'status' => (string)($entry['status'] ?? 'queued'),
            'progress' => (int)($entry['progress'] ?? 0),
            'total' => 0,
            'message' => (string)($entry['message'] ?? ''),
            'created' => (int)($entry['created'] ?? 0),
            'finished' => $entry['finished'] ?? null,
            'result' => null,
        ];
    }
    $params = is_array($entry['params'] ?? null) ? $entry['params'] : [];
    $defaults = [
        'file' => (string)($entry['file'] ?? ''),
        'size' => (int)($entry['size'] ?? 0),
        'entries' => $entry['count'] ?? null,
        'download_name' => (string)($entry['name'] ?? ''),
        'mode' => (string)($params['mode'] ?? 'store'),
    ];
    $result = is_array($job['result'] ?? null) ? $job['result'] : [];
    $result = array_merge($defaults, $result);
    if ((string)($result['download_name'] ?? '') === '') {
        $result['download_name'] = tn_dl_download_name($entry);
    }
    $job['result'] = $result;
    return $job;
}

/** 去重复用响应：{job, entry, reused:true}。 */
function tn_dl_reuse(array $entry): array
{
    return ['job' => tn_dl_job_for_entry($entry), 'entry' => tn_dl_out($entry), 'reused' => true];
}

/* -------------------- 去重签名 -------------------- */

function tn_dl_sig_files(array $paths, string $mode): string
{
    $paths = array_values(array_filter($paths, 'is_string'));
    sort($paths, SORT_STRING);
    return sha1((string)json_encode(['files', $paths, $mode], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function tn_dl_sig_camera(string $camera, string $date): string
{
    return sha1((string)json_encode(['camera', $camera, $date], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/**
 * 按签名找可复用条目：优先进行中（queued/running），其次已完成且文件存在未过期。
 * 调用前应先 tn_dl_sync() 把刚结束的 job 合并进注册表。
 */
function tn_dl_find_sig(string $sig, string $fp = ''): ?array
{
    if ($sig === '') {
        return null;
    }
    $reg = tn_dl_read();
    $now = time();
    $ttl = tn_dl_ttl_seconds();
    $active = null;
    $activeTs = -1;
    $done = null;
    $doneTs = -1;
    foreach ($reg['entries'] as $entry) {
        if ((string)($entry['sig'] ?? '') !== $sig) {
            continue;
        }
        // Content fingerprint must match too; legacy entries without fp are not reused.
        if ($fp !== '' && (string)($entry['fp'] ?? '') !== $fp) {
            continue;
        }
        $status = (string)($entry['status'] ?? '');
        $created = (int)($entry['created'] ?? 0);
        if ($status === 'queued' || $status === 'running') {
            if ($created >= $activeTs) {
                $active = $entry;
                $activeTs = $created;
            }
        } elseif ($status === 'done') {
            $base = (int)($entry['finished'] ?? 0) ?: $created;
            if ($base > 0 && $base + $ttl < $now) {
                continue;
            }
            if (!tn_dl_entry_available($entry)) {
                continue;
            }
            if ($created >= $doneTs) {
                $done = $entry;
                $doneTs = $created;
            }
        }
    }
    return $active ?? $done;
}

/* -------------------- 注册 / 修改 / 删除 -------------------- */

/** 新建条目（job 刚创建后调用）。$opts: kind/name/title/source/count/bytes/sig/auto/params。 */
function tn_dl_register(array $job, array $opts = []): array
{
    $id = (string)($job['id'] ?? '');
    if (!tn_job_id_ok($id)) {
        throw new RuntimeException('任务 id 非法');
    }
    $params = is_array($opts['params'] ?? null) ? $opts['params'] : [];
    $name = trim((string)($opts['name'] ?? ''));
    if ($name === '') {
        $name = 'TankNAS-' . date('Ymd-Hi', (int)($job['created'] ?? time())) . '.zip';
    }
    $kind = (string)($opts['kind'] ?? 'files');
    if (!in_array($kind, ['files', 'camera'], true)) {
        $kind = 'files';
    }
    $status = (string)($job['status'] ?? 'queued');
    if (!in_array($status, ['queued', 'running', 'done', 'error', 'cancelled'], true)) {
        $status = 'queued';
    }
    $entry = [
        'id' => $id,
        'kind' => $kind,
        'name' => $name,
        'title' => (string)($opts['title'] ?? ($job['title'] ?? '打包下载')),
        'source' => (string)($opts['source'] ?? ''),
        'count' => array_key_exists('count', $opts) && $opts['count'] !== null ? (int)$opts['count'] : null,
        'bytes' => array_key_exists('bytes', $opts) && $opts['bytes'] !== null ? (int)$opts['bytes'] : null,
        'size' => 0,
        'status' => $status,
        'progress' => 0,
        'message' => $status === 'queued' ? '排队中' : (string)($job['message'] ?? ''),
        'file' => '',
        'sig' => (string)($opts['sig'] ?? ''),
        'fp' => (string)($opts['fp'] ?? ''),
        'auto' => !empty($opts['auto']) ? 1 : 0,
        'params' => $params,
        'created' => (int)($job['created'] ?? time()),
        'finished' => null,
        'expires' => null,
        'downloaded' => 0,
        'last_download' => null,
        'error' => null,
    ];
    tn_dl_update(function (array &$reg) use ($entry): void {
        $reg['entries'][$entry['id']] = $entry;
    });
    return $entry;
}

function tn_dl_patch(string $id, array $patch): ?array
{
    if (!tn_job_id_ok($id)) {
        return null;
    }
    $patched = tn_dl_update(function (array &$reg) use ($id, $patch) {
        $entry = $reg['entries'][$id] ?? null;
        if (!is_array($entry)) {
            return null;
        }
        $reg['entries'][$id] = array_merge($entry, $patch);
        return $reg['entries'][$id];
    });
    return is_array($patched) ? $patched : null;
}

function tn_dl_remove(string $id): ?array
{
    if (!tn_job_id_ok($id)) {
        return null;
    }
    $removed = tn_dl_update(function (array &$reg) use ($id) {
        $entry = $reg['entries'][$id] ?? null;
        unset($reg['entries'][$id]);
        return is_array($entry) ? $entry : null;
    });
    return is_array($removed) ? $removed : null;
}

function tn_dl_remove_many(array $ids): int
{
    $ids = array_values(array_filter($ids, 'is_string'));
    if (!$ids) {
        return 0;
    }
    $n = tn_dl_update(function (array &$reg) use ($ids): int {
        $removed = 0;
        foreach ($ids as $id) {
            if (isset($reg['entries'][$id])) {
                unset($reg['entries'][$id]);
                $removed++;
            }
        }
        return $removed;
    });
    return (int)$n;
}

/** 记录一次成功发起的下载（下载中心计数）。 */
function tn_dl_mark_downloaded(string $id): void
{
    if (!tn_job_id_ok($id)) {
        return;
    }
    try {
        tn_dl_update(function (array &$reg) use ($id): void {
            if (!isset($reg['entries'][$id]) || !is_array($reg['entries'][$id])) {
                return;
            }
            $reg['entries'][$id]['downloaded'] = (int)($reg['entries'][$id]['downloaded'] ?? 0) + 1;
            $reg['entries'][$id]['last_download'] = time();
        });
    } catch (Throwable $e) {
        error_log('[tanknas downloads] mark: ' . $e->getMessage());
    }
}

/* -------------------- 文件删除 -------------------- */

/** 条目可能对应的 ZIP 路径（含失败残包）。 */
function tn_dl_residual_paths(array $entry): array
{
    $paths = [];
    $file = (string)($entry['file'] ?? '');
    if ($file !== '') {
        $paths[] = $file;
    }
    $id = (string)($entry['id'] ?? '');
    if ($id !== '' && tn_job_id_ok($id)) {
        $paths[] = tn_dl_zip_path_for($id);
        $paths[] = TN_TMP . '/zips/' . $id . '.zip';
        $job = tn_job_read($id);
        if (is_array($job) && is_array($job['result'] ?? null)) {
            $jobFile = (string)($job['result']['file'] ?? '');
            if ($jobFile !== '') {
                $paths[] = $jobFile;
            }
        }
    }
    $out = [];
    foreach ($paths as $path) {
        if (!in_array($path, $out, true)) {
            $out[] = $path;
        }
    }
    return $out;
}

/** 删除条目关联的 ZIP（只删 ZIP 根目录里的真实文件），返回释放字节数。 */
function tn_dl_delete_files(array $entry): int
{
    $freed = 0;
    $seen = [];
    foreach (tn_dl_residual_paths($entry) as $path) {
        $real = tn_dl_allowed_real($path);
        if ($real === null || isset($seen[$real])) {
            continue;
        }
        $seen[$real] = true;
        $size = (int)@filesize($real);
        if (@unlink($real)) {
            $freed += $size;
        }
    }
    return $freed;
}

/* -------------------- 活动项状态同步 -------------------- */

/** 单个活动条目：读 job，返回要并入注册表的 patch；无需变更返回 null。 */
function tn_dl_sync_one(array $entry): ?array
{
    $id = (string)($entry['id'] ?? '');
    if (!tn_job_id_ok($id)) {
        return null;
    }
    $now = time();
    $job = tn_job_read($id);
    if (!is_array($job)) {
        // job 文件已被清理（或从未落盘），任务不可能再完成
        tn_dl_delete_files($entry);
        return [
            'status' => 'error',
            'progress' => 0,
            'message' => '任务已中断，请重试',
            'error' => '任务已中断，请重试',
            'finished' => $now,
        ];
    }
    $jobStatus = (string)($job['status'] ?? '');
    if ($jobStatus === 'done') {
        $result = is_array($job['result'] ?? null) ? $job['result'] : [];
        $finished = (int)($job['finished'] ?? 0) ?: $now;
        $patch = [
            'status' => 'done',
            'progress' => 100,
            'message' => '完成',
            'file' => (string)($result['file'] ?? ''),
            'size' => (int)($result['size'] ?? 0),
            'finished' => $finished,
            'expires' => $finished + tn_dl_ttl_seconds(),
            'error' => null,
        ];
        // 文件夹打包建条目时未扫描目录，count/bytes 为 null；done 后从 job 结果补记实际条目数
        // （只补缺失值，不覆盖 camera 已有 count；bytes 保持不动）
        if (($entry['count'] ?? null) === null && isset($result['entries'])) {
            $patch['count'] = (int)$result['entries'];
        }
        return $patch;
    }
    if ($jobStatus === 'error') {
        tn_dl_delete_files($entry);
        $message = trim((string)($job['message'] ?? ''));
        $error = trim((string)($job['error'] ?? ''));
        return [
            'status' => 'error',
            'progress' => 0,
            'message' => $message !== '' ? $message : '任务失败',
            'error' => $error !== '' ? $error : ($message !== '' ? $message : '任务失败'),
            'finished' => (int)($job['finished'] ?? 0) ?: $now,
        ];
    }
    if ($jobStatus === 'cancelled') {
        tn_dl_delete_files($entry);
        return [
            'status' => 'cancelled',
            'progress' => 0,
            'message' => '已取消',
            'finished' => (int)($job['finished'] ?? 0) ?: $now,
        ];
    }
    // 排队/执行中：worker 进程已经不在了（或排太久没人认领）视为中断。
    // 只针对已被 worker 认领的任务；排队等并发槽的任务 pid=null，不能按龄误杀。
    $updated = (int)($job['updated'] ?? 0);
    $pid = (int)($job['pid'] ?? 0);
    $claimed = ($job['started'] ?? null) !== null || $jobStatus === 'running';
    $alive = null;
    if ($pid > 0 && function_exists('posix_kill')) {
        $alive = @posix_kill($pid, 0);
    }
    if ($claimed && $updated > 0 && $now - $updated > 180 && ($pid <= 0 || $alive === false)) {
        tn_dl_delete_files($entry);
        return [
            'status' => 'error',
            'progress' => 0,
            'message' => '任务已中断，请重试',
            'error' => '任务已中断，请重试',
            'finished' => $now,
        ];
    }
    if ($jobStatus === 'running' && (string)($entry['status'] ?? '') === 'queued') {
        return ['status' => 'running', 'message' => '执行中'];
    }
    return null;
}

/** 活动条目状态从 job 合并（$id 为空时同步全部活动项）。任何异常都不外抛。 */
function tn_dl_sync(?string $id = null): void
{
    try {
        $patches = [];
        foreach (tn_dl_read()['entries'] as $entryId => $entry) {
            if ($id !== null && $entryId !== $id) {
                continue;
            }
            $status = (string)($entry['status'] ?? '');
            if ($status !== 'queued' && $status !== 'running') {
                continue;
            }
            $patch = tn_dl_sync_one($entry);
            if (is_array($patch) && $patch) {
                $patches[$entryId] = $patch;
            }
        }
        if (!$patches) {
            return;
        }
        tn_dl_update(function (array &$reg) use ($patches): void {
            foreach ($patches as $entryId => $patch) {
                $current = $reg['entries'][$entryId] ?? null;
                if (!is_array($current)) {
                    continue;
                }
                // 期间被取消/删除的条目不再合并（避免把 cancelled 复活成 done）
                if (!in_array((string)($current['status'] ?? ''), ['queued', 'running'], true)) {
                    continue;
                }
                $reg['entries'][$entryId] = array_merge($current, $patch);
            }
        });
    } catch (Throwable $e) {
        error_log('[tanknas downloads] sync: ' . $e->getMessage());
    }
}

/* -------------------- 清理 -------------------- */

/**
 * 清理注册表：TTL 过期、文件丢失的 done 条目、总容量超过 max_gb 时从旧删。
 * 默认 60 秒节流（meta.last_reap）；$force=true 立即执行。
 */
function tn_dl_reap(bool $force = false): array
{
    $out = ['removed' => 0, 'freed' => 0, 'throttled' => false];
    try {
        $reg = tn_dl_read();
        $now = time();
        if (!$force && $now - (int)($reg['meta']['last_reap'] ?? 0) < 60) {
            $out['throttled'] = true;
            return $out;
        }
        // 先登记清理时间，避免并发请求重复清理
        tn_dl_update(function (array &$reg) use ($now): void {
            if (!is_array($reg['meta'] ?? null)) {
                $reg['meta'] = [];
            }
            $reg['meta']['last_reap'] = $now;
        });
        $reg = tn_dl_read();
        $ttl = tn_dl_ttl_seconds();
        $maxBytes = tn_dl_max_bytes();
        $remove = [];
        $doneEntries = [];
        foreach ($reg['entries'] as $entryId => $entry) {
            $status = (string)($entry['status'] ?? '');
            if (!in_array($status, ['done', 'error', 'cancelled'], true)) {
                continue;
            }
            $base = (int)($entry['finished'] ?? 0) ?: (int)($entry['created'] ?? 0);
            if ($base > 0 && $base + $ttl < $now) {
                $remove[$entryId] = $entry;
                continue;
            }
            if ($status === 'done') {
                if (!tn_dl_entry_available($entry)) {
                    // 文件丢了，条目留着只会让用户点下载失败
                    $remove[$entryId] = $entry;
                    tn_log('downloads: ZIP 文件丢失，移除条目 ' . $entryId);
                    continue;
                }
                $doneEntries[$entryId] = $entry;
            }
        }
        if ($maxBytes > 0) {
            $used = 0;
            foreach ($reg['entries'] as $entryId => $entry) {
                if (isset($remove[$entryId])) {
                    continue;
                }
                if ((string)($entry['status'] ?? '') === 'done') {
                    $used += (int)($entry['size'] ?? 0);
                }
            }
            if ($used > $maxBytes) {
                uasort($doneEntries, function (array $a, array $b): int {
                    $ta = (int)($a['finished'] ?? 0) ?: (int)($a['created'] ?? 0);
                    $tb = (int)($b['finished'] ?? 0) ?: (int)($b['created'] ?? 0);
                    return $ta <=> $tb;
                });
                foreach ($doneEntries as $entryId => $entry) {
                    if ($used <= $maxBytes) {
                        break;
                    }
                    $remove[$entryId] = $entry;
                    $used -= (int)($entry['size'] ?? 0);
                }
            }
        }
        if (!$remove) {
            return $out;
        }
        foreach ($remove as $entry) {
            $out['freed'] += tn_dl_delete_files($entry);
        }
        tn_dl_update(function (array &$reg) use ($remove): void {
            foreach (array_keys($remove) as $entryId) {
                unset($reg['entries'][$entryId]);
            }
        });
        $out['removed'] = count($remove);
        tn_log('downloads: 清理 ' . $out['removed'] . ' 个条目，释放 ' . tn_bytes_human((int)$out['freed']));
    } catch (Throwable $e) {
        error_log('[tanknas downloads] reap: ' . $e->getMessage());
    }
    return $out;
}

/** 清理全部非活动条目（done/error/cancelled）及文件。 */
function tn_dl_clear_finished(): array
{
    $reg = tn_dl_read();
    $ids = [];
    foreach ($reg['entries'] as $entryId => $entry) {
        $status = (string)($entry['status'] ?? '');
        if (in_array($status, ['done', 'error', 'cancelled'], true)) {
            $ids[] = $entryId;
        }
    }
    $freed = 0;
    foreach ($ids as $entryId) {
        $entry = $reg['entries'][$entryId] ?? null;
        if (is_array($entry)) {
            $freed += tn_dl_delete_files($entry);
        }
    }
    if ($ids) {
        tn_dl_remove_many($ids);
    }
    return [
        'cleared' => count($ids),
        'freed' => $freed,
        'kept' => count(tn_dl_read()['entries']),
        'cleared_ids' => $ids,
    ];
}
