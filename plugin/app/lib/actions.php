<?php
/** API action implementations. */
declare(strict_types=1);

function tn_action_bootstrap(): array
{
    $var = tn_var();
    $cfg = tn_config();
    return [
        'user' => tn_user(),
        'hostname' => gethostname() ?: 'tanknas',
        'version' => TN_VERSION,
        'time' => date('c'),
        'unraid' => [
            'version' => tn_unraid_version(),
            'name' => (string)($var['NAME'] ?? ''),
            'timezone' => (string)($var['timeZone'] ?? ''),
            'md_state' => (string)($var['mdState'] ?? 'STOPPED'),
        ],
        'csrf' => tn_csrf(),
        'chunk_size' => tn_chunk_size(),
        'upload_max' => (string)ini_get('upload_max_filesize'),
        'post_max' => (string)ini_get('post_max_size'),
        'roots' => tn_roots(),
        'tailscale' => [
            'installed' => is_file('/usr/local/sbin/tailscale'),
            'enabled' => (bool)($cfg['tailscale']['enabled'] ?? false),
            'hostname' => (string)($cfg['tailscale']['hostname'] ?? 'tanknas'),
        ],
        'links' => [
            'unraid' => '/Main',
            'settings' => '/Settings',
            'shares' => '/Shares',
            'users' => '/Users',
            'docker' => '/Docker',
            'plugins' => '/Plugins',
        ],
    ];
}

function tn_action_dashboard(): array
{
    $metrics = tn_metrics();
    $storage = tn_storage();
    $ts = tn_ts_status();
    $notif = tn_notifications();
    $health = tn_health($storage, $metrics, $ts, $notif);

    $docker = ['available' => tn_docker_available(), 'containers' => [], 'running' => 0, 'total' => 0];
    if ($docker['available']) {
        $all = tn_docker_list(false);
        $docker['running'] = (int)($all['running'] ?? 0);
        $docker['total'] = (int)($all['total'] ?? 0);
        $names = array_slice($all['containers'] ?? [], 0, 8);
        $docker['containers'] = array_map(fn($c) => [
            'id' => $c['id'],
            'name' => $c['name'],
            'image' => $c['image'],
            'running' => $c['running'],
            'state' => $c['state'],
            'status' => $c['status'],
            'health' => $c['health'],
        ], $names);
    }

    $syslog = tn_syslog(6);
    $var = tn_var();
    return [
        'metrics' => $metrics,
        'storage' => $storage,
        'health' => $health,
        'docker' => $docker,
        'tailscale' => $ts,
        'devices' => tn_devices_summary(),
        'notifications' => [
            'count' => $notif['count'],
            'alert_count' => $notif['alert_count'],
            'latest' => array_slice($notif['unread'], 0, 5),
        ],
        'logs' => $syslog['lines'],
        'system' => [
            'name' => (string)($var['NAME'] ?? ''),
            'version' => tn_unraid_version(),
            'uptime' => tn_uptime(),
            'hostname' => gethostname() ?: '',
            'time' => date('c'),
        ],
    ];
}

function tn_action_metrics(): array
{
    return tn_metrics();
}

function tn_action_storage(): array
{
    $storage = tn_storage();
    $storage['docker'] = ['available' => tn_docker_available()];
    return $storage;
}

function tn_action_smart(): array
{
    $disk = (string)tn_param('disk', '');
    if ($disk === '') {
        tn_fail(400, 'bad_request', '缺少磁盘参数');
    }
    return tn_smart($disk, (bool)tn_param('force', false));
}

function tn_action_shares_refresh(): array
{
    if (!is_file(TN_FLASH . '/scripts/share-sizes.sh')) {
        tn_fail(500, 'missing_script', '统计脚本不存在');
    }
    $job = tn_job_new('share_sizes', '统计共享容量', []);
    return ['job' => $job];
}

function tn_action_files_list(): array
{
    $path = (string)tn_param('path', '/mnt/user');
    $hidden = (string)tn_param('hidden', '0') === '1';
    $limit = (int)tn_param('limit', 200);
    $offset = (int)tn_param('offset', 0);
    $type = (string)tn_param('type', 'all');
    return tn_list_dir($path, $hidden, $limit, $offset, $type);
}

function tn_action_files_roots(): array
{
    return ['roots' => tn_roots()];
}

function tn_action_files_stat(): array
{
    $path = (string)tn_param('path', '');
    return tn_stat_path($path);
}

function tn_action_files_search(): array
{
    return tn_search_files((string)tn_param('path', '/mnt/user'), (string)tn_param('q', ''), (int)tn_param('limit', 300));
}

function tn_action_files_thumb(): void
{
    $path = (string)tn_param('path', '');
    $tier = (string)tn_param('tier', '');
    if ($tier === '') {
        $tier = tn_media_tier_from_width((int)tn_param('w', 240));
    }
    tn_media_thumb_serve($path, $tier);
}

function tn_action_files_raw(): void
{
    tn_stream_path((string)tn_param('path', ''), false);
}

function tn_action_files_download(): void
{
    tn_stream_path((string)tn_param('path', ''), true);
}

function tn_action_files_preview(): array
{
    return tn_preview((string)tn_param('path', ''));
}

function tn_paths_array(string $key = 'paths'): array
{
    $raw = (string)tn_param($key, '[]');
    $arr = json_decode($raw, true);
    if (!is_array($arr) || count($arr) === 0) {
        throw new RuntimeException('没有选择文件');
    }
    $out = [];
    foreach ($arr as $p) {
        if (!is_string($p) || $p === '') {
            throw new RuntimeException('路径参数非法');
        }
        $safe = tn_safe_entry($p, true);
        $root = tn_root_for($safe);
        if ($root !== null && $safe === $root['path']) {
            throw new RuntimeException('不能操作根目录');
        }
        $out[] = $safe;
    }
    return array_values(array_unique($out));
}

function tn_action_files_upload_status(): array
{
    return tn_upload_status((string)tn_param('upload_id', ''));
}

function tn_action_files_mkdir(): array
{
    return tn_mkdir((string)tn_param('path', ''), (string)tn_param('name', ''));
}

function tn_action_files_rename(): array
{
    return tn_rename((string)tn_param('path', ''), (string)tn_param('name', ''));
}

function tn_action_files_delete(): array
{
    $paths = tn_paths_array();
    $job = tn_job_new('delete', '删除 ' . count($paths) . ' 项', ['paths' => $paths]);
    return ['job' => $job];
}

function tn_action_files_copy(bool $move = false): array
{
    $paths = tn_paths_array();
    $dest = tn_safe_path((string)tn_param('dest', ''), true);
    if (!is_dir($dest)) {
        throw new RuntimeException('目标不是目录');
    }
    $pairs = [];
    foreach ($paths as $src) {
        if (is_dir($src) && !is_link($src)) {
            $real = realpath($src);
            if ($real !== false && ($dest === $real || str_starts_with($dest, $real . '/'))) {
                throw new RuntimeException('不能复制/移动到自身内部: ' . basename($src));
            }
        }
        $target = rtrim($dest, '/') . '/' . basename($src);
        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException('目标已存在: ' . basename($src));
        }
        $pairs[] = [$src, $target];
    }
    $job = tn_job_new($move ? 'move' : 'copy', ($move ? '移动 ' : '复制 ') . count($pairs) . ' 项', [
        'pairs' => $pairs,
        'dest' => $dest,
    ]);
    return ['job' => $job];
}

function tn_action_files_zip(): array
{
    $paths = tn_fs_prune_paths(tn_paths_array());
    if (!$paths) throw new RuntimeException('没有可压缩的文件');
    $mode = (string)tn_param('mode', 'store');
    if (!in_array($mode, ['store', 'auto', 'deflate'], true)) $mode = 'store';
    $auto = (string)tn_param('auto', '0') === '1';
    $force = (string)tn_param('force', '0') === '1';
    $name = trim((string)tn_param('name', ''));
    if ($name === '') $name = 'TankNAS-' . date('Ymd-Hi') . '.zip';
    if (!str_ends_with(strtolower($name), '.zip')) $name .= '.zip';
    $name = preg_replace('/[\x00-\x1f\/\\\\]+/', '_', $name) ?: ('TankNAS-' . date('Ymd-Hi') . '.zip');
    $source = trim((string)tn_param('source', ''));
    if ($source === '') {
        $source = count($paths) === 1 ? $paths[0] : '多选 ' . count($paths) . ' 项';
    }
    $sig = tn_dl_sig_files($paths, $mode);
    $fp = tn_fs_fingerprint($paths);

    // 先把刚结束的 job 合并进注册表、顺手清理过期包，再按签名去重（重复点击直接复用旧包）
    tn_dl_sync();
    tn_dl_reap();
    if (!$force) {
        $hit = tn_dl_find_sig($sig, $fp);
        if ($hit !== null) {
            return tn_dl_reuse($hit);
        }
    }

    $params = ['paths' => $paths, 'mode' => $mode, 'name' => $name];
    $job = tn_job_new('zip', '打包 ' . count($paths) . ' 项', $params + ['auto' => $auto ? 1 : 0, 'source' => $source]);
    $entry = tn_dl_register($job, [
        'kind' => 'files',
        'name' => $name,
        'source' => $source,
        'sig' => $sig,
        'fp' => $fp,
        'auto' => $auto ? 1 : 0,
        'params' => $params,
    ]);
    return ['job' => $job, 'entry' => tn_dl_out($entry)];
}

function tn_action_files_unzip(): array
{
    $src = tn_safe_entry((string)tn_param('path', ''), true);
    if (!is_file($src)) {
        throw new RuntimeException('不是文件');
    }
    $base = pathinfo(basename($src), PATHINFO_FILENAME);
    $dest = dirname($src) . '/' . $base;
    if (file_exists($dest)) {
        throw new RuntimeException('解压目录已存在: ' . basename($dest));
    }
    $dest = tn_safe_path($dest, true, true);
    $job = tn_job_new('unzip', '解压 ' . basename($src), ['archive' => $src, 'dest' => $dest]);
    return ['job' => $job];
}

function tn_action_files_upload(): array
{
    $phase = (string)tn_param('phase', '');
    switch ($phase) {
        case 'start':
            return tn_upload_start(
                (string)tn_param('dir', ''),
                (string)tn_param('name', ''),
                (int)tn_param('size', 0),
                (int)tn_param('mtime', 0),
                (string)tn_param('conflict', 'rename')
            );
        case 'chunk':
            return tn_upload_chunk((string)tn_param('upload_id', ''));
        case 'finish':
            return tn_upload_finish((string)tn_param('upload_id', ''));
        case 'abort':
            tn_upload_cleanup((string)tn_param('upload_id', ''));
            return ['ok' => true];
        default:
            throw new RuntimeException('未知的上传阶段');
    }
}

function tn_action_jobs_list(): array
{
    return ['jobs' => tn_job_list((int)tn_param('limit', 30))];
}

function tn_action_jobs_status(): array
{
    $id = (string)tn_param('id', '');
    $job = tn_job_read($id);
    if (!$job) {
        tn_fail(404, 'no_job', '任务不存在');
    }
    return ['job' => $job];
}

function tn_action_jobs_cancel(): array
{
    return ['job' => tn_job_cancel((string)tn_param('id', ''))];
}

function tn_action_jobs_download(): void
{
    $id = (string)tn_param('id', '');
    $job = tn_job_read($id);
    $file = is_array($job) ? tn_dl_result_file($job) : null;
    if ($file === null) {
        http_response_code(404);
        exit;
    }
    // 旧链接也计入下载中心统计（仅当条目存在）
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        tn_dl_mark_downloaded($id);
    }
    tn_output_file($file['path'], $file['name'], true);
}

/* -------------------- 下载中心 -------------------- */

function tn_dl_action_id(): string
{
    $id = trim((string)tn_param('id', ''));
    if ($id === '' || !tn_job_id_ok($id)) {
        tn_fail(400, 'bad_request', '缺少下载任务 id');
    }
    return $id;
}

/** 取条目并先把活动项状态与 job 同步对齐；不存在则 404。 */
function tn_dl_action_entry(string $id): array
{
    tn_dl_sync($id);
    $entry = tn_dl_get($id);
    if ($entry === null) {
        tn_fail(404, 'download_not_found', '下载任务不存在');
    }
    return $entry;
}

function tn_action_downloads_list(): array
{
    tn_dl_sync();
    tn_dl_reap();
    $limit = max(1, min(200, (int)tn_param('limit', 100)));
    $all = tn_dl_all();
    $entries = array_map('tn_dl_out', array_slice($all, 0, $limit));
    return [
        'entries' => $entries,
        'stats' => tn_dl_stats($all),
        'config' => tn_dl_config(),
        'disk' => tn_dl_disk(),
    ];
}

function tn_action_downloads_status(): array
{
    $entry = tn_dl_action_entry(tn_dl_action_id());
    return ['entry' => tn_dl_out($entry)];
}

function tn_action_downloads_download(): void
{
    $id = tn_dl_action_id();
    tn_dl_sync($id);
    $entry = tn_dl_get($id);
    $file = is_array($entry) ? tn_dl_entry_file($entry) : null;
    if ($file === null) {
        http_response_code(404);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        tn_dl_mark_downloaded($id);
    }
    tn_output_file($file['path'], $file['name'], true);
}

function tn_action_downloads_cancel(): array
{
    $id = tn_dl_action_id();
    $entry = tn_dl_action_entry($id);
    if (in_array((string)($entry['status'] ?? ''), ['queued', 'running'], true)) {
        if (tn_job_read($id) !== null) {
            try {
                tn_job_cancel($id);
            } catch (Throwable $e) {
                // 任务状态文件可能已被清理，忽略
            }
        }
        tn_dl_sync($id);
        $entry = tn_dl_get($id) ?? $entry;
    }
    // 取消后删除半成品包（已完成的包也一并删掉，取消即放弃结果）
    $freed = tn_dl_delete_files($entry);
    tn_dl_patch($id, [
        'status' => 'cancelled',
        'message' => '已取消',
        'progress' => 0,
        'finished' => time(),
        'error' => null,
    ]);
    $entry = tn_dl_get($id) ?? $entry;
    tn_audit('downloads.cancel', ['id' => $id, 'freed' => $freed]);
    return ['entry' => tn_dl_out($entry), 'cancelled' => true];
}

function tn_action_downloads_delete(): array
{
    $id = tn_dl_action_id();
    $entry = tn_dl_action_entry($id);
    if (in_array((string)($entry['status'] ?? ''), ['queued', 'running'], true)) {
        if (tn_job_read($id) !== null) {
            try {
                tn_job_cancel($id);
            } catch (Throwable $e) {
                // 忽略
            }
        }
        tn_dl_sync($id);
        $entry = tn_dl_get($id) ?? $entry;
    }
    $freed = tn_dl_delete_files($entry);
    tn_dl_remove($id);
    tn_audit('downloads.delete', ['id' => $id, 'freed' => $freed]);
    return ['deleted' => true, 'freed' => $freed];
}

function tn_action_downloads_clear(): array
{
    tn_dl_sync();
    $res = tn_dl_clear_finished();
    tn_audit('downloads.clear', ['cleared' => $res['cleared'], 'freed' => $res['freed']]);
    return $res;
}

function tn_action_downloads_retry(): array
{
    $id = tn_dl_action_id();
    $entry = tn_dl_action_entry($id);
    $status = (string)($entry['status'] ?? '');
    if (!in_array($status, ['error', 'cancelled'], true)) {
        tn_fail(400, 'retry_not_allowed', '只有失败或已取消的任务可以重试');
    }
    $params = is_array($entry['params'] ?? null) ? $entry['params'] : [];
    $kind = (string)($entry['kind'] ?? 'files');
    $auto = (int)($entry['auto'] ?? 0) === 1;
    if ($kind === 'camera') {
        // 重新扫描当天录像（旧文件可能已被 TTL/人工清理），再建任务
        $plan = tn_camera_zip_plan((string)($params['camera'] ?? ''), (string)($params['date'] ?? ''));
        $title = $plan['title'];
        $name = $plan['name'];
        $source = $plan['source'];
        $entryCount = $plan['count'];
        $entryBytes = $plan['bytes'];
        $newParams = ['camera' => (string)($params['camera'] ?? ''), 'date' => (string)($params['date'] ?? '')];
        $spec = ['paths' => $plan['paths'], 'mode' => 'store', 'name' => $name, 'auto' => $auto ? 1 : 0, 'source' => $source];
        $titleFallback = '打包 ' . $plan['count'] . ' 段录像 · ' . (string)($params['date'] ?? '');
    } else {
        $paths = array_values(array_filter((array)($params['paths'] ?? []), 'is_string'));
        foreach ($paths as $p) {
            tn_safe_entry($p, true);
        }
        if (!$paths) {
            tn_fail(400, 'retry_not_allowed', '任务参数缺失，无法重试');
        }
        $mode = (string)($params['mode'] ?? 'store');
        if (!in_array($mode, ['store', 'auto', 'deflate'], true)) $mode = 'store';
        $name = trim((string)($params['name'] ?? ''));
        if ($name === '') $name = (string)($entry['name'] ?? '');
        if ($name === '') $name = 'TankNAS-' . date('Ymd-Hi') . '.zip';
        $source = (string)($entry['source'] ?? '');
        $entryCount = null;
        $entryBytes = null;
        $newParams = ['paths' => $paths, 'mode' => $mode, 'name' => $name];
        $spec = ['paths' => $paths, 'mode' => $mode, 'name' => $name, 'auto' => $auto ? 1 : 0, 'source' => $source];
        $titleFallback = trim((string)($entry['title'] ?? '')) ?: '打包 ' . count($paths) . ' 项';
    }
    $fp = $kind === 'camera'
        ? sha1((string)json_encode([$entryCount, $entryBytes]))
        : tn_fs_fingerprint($paths);
    $job = tn_job_new('zip', $title ?? $titleFallback, $spec);
    $newEntry = tn_dl_register($job, [
        'kind' => $kind === 'camera' ? 'camera' : 'files',
        'name' => $name,
        'title' => $title ?? $titleFallback,
        'source' => $source,
        'count' => $entryCount,
        'bytes' => $entryBytes,
        'sig' => (string)($entry['sig'] ?? ''),
        'fp' => $fp,
        'auto' => $auto ? 1 : 0,
        'params' => $newParams,
    ]);
    tn_dl_delete_files($entry);
    tn_dl_remove($id);
    tn_audit('downloads.retry', ['id' => $id, 'new_id' => $job['id']]);
    return ['entry' => tn_dl_out($newEntry), 'job' => $job];
}

function tn_action_docker_list(): array
{
    return tn_docker_list((string)tn_param('stats', '0') === '1');
}

function tn_action_docker_stats(): array
{
    return ['stats' => tn_docker_stats((bool)tn_param('force', false))];
}

function tn_action_docker_inspect(): array
{
    return tn_docker_inspect((string)tn_param('id', ''));
}

function tn_action_docker_logs(): array
{
    return tn_docker_logs((string)tn_param('id', ''), (int)tn_param('lines', 200));
}

function tn_action_docker_action(string $op): array
{
    return tn_docker_action($op, (string)tn_param('id', ''));
}

function tn_action_users(): array
{
    return tn_users();
}

function tn_action_logs_syslog(): array
{
    return tn_syslog((int)tn_param('lines', 300), (string)tn_param('filter', ''));
}

function tn_action_logs_audit(): array
{
    return tn_audit_log((int)tn_param('lines', 300));
}

function tn_action_notifications(): array
{
    return tn_notifications();
}

function tn_action_notifications_read(): array
{
    $file = (string)tn_param('file', '');
    return ['ok' => tn_notification_archive($file)];
}

function tn_action_tasks(): array
{
    return tn_tasks();
}

function tn_action_system_info(): array
{
    return tn_system_info();
}

function tn_action_network(): array
{
    return ['network' => tn_network_info(), 'tailscale' => tn_ts_status()];
}

function tn_action_devices_list(): array
{
    $data = tn_devices_load();
    $state = tn_devices_state_load();
    $items = [];
    foreach ($data['items'] as $d) {
        $items[] = tn_device_public($d);
    }
    return [
        'items' => $items,
        'state' => is_array($state['items'] ?? null) ? $state['items'] : [],
        'updated' => (int)($state['updated'] ?? 0),
        'gateway' => tn_devices_gateway_info(),
        'watch' => tn_devices_watch_info(),
        'lan' => tn_lan_info(),
        'now' => time(),
    ];
}

function tn_action_devices_save(): array
{
    $raw = (string)tn_param('device', '');
    $in = json_decode($raw, true);
    if (!is_array($in)) {
        tn_fail(400, 'bad_request', '设备参数无效');
    }
    $data = tn_devices_load(true);
    $id = trim((string)($in['id'] ?? ''));
    $existing = $id !== '' ? tn_devices_find($data, $id) : null;
    $device = tn_device_normalize($in, $existing, true);
    if ($device === null) {
        tn_fail(400, 'bad_device', '设备参数无效');
    }
    $device['updated'] = time();
    if ($existing !== null) {
        foreach ($data['items'] as $i => $item) {
            if ((string)$item['id'] === $id) {
                $data['items'][$i] = $device;
                break;
            }
        }
    } else {
        $used = array_map(static fn($d) => (string)$d['id'], $data['items']);
        if (in_array((string)$device['id'], $used, true)) {
            $device['id'] = 'dev-' . substr(tn_random_id(4), 0, 8);
        }
        $device['created'] = time();
        $data['items'][] = $device;
    }
    if (!tn_devices_save($data)) {
        tn_fail(500, 'save_failed', '保存设备失败（闪存不可写？）');
    }
    tn_audit('devices.save', ['id' => $device['id'], 'name' => $device['name'], 'ip' => $device['ip'], 'new' => $existing === null]);
    return ['device' => tn_device_public($device), 'items' => array_map('tn_device_public', $data['items'])];
}

function tn_action_devices_delete(): array
{
    $id = trim((string)tn_param('id', ''));
    if ($id === '') {
        tn_fail(400, 'bad_request', '缺少设备 ID');
    }
    $data = tn_devices_load(true);
    $existing = tn_devices_find($data, $id);
    if ($existing === null) {
        tn_fail(404, 'not_found', '设备不存在');
    }
    $data['items'] = array_values(array_filter($data['items'], static fn($d) => (string)$d['id'] !== $id));
    if (!tn_devices_save($data)) {
        tn_fail(500, 'save_failed', '保存设备失败');
    }
    $state = tn_devices_state_load();
    unset($state['items'][$id]);
    tn_devices_state_save($state);
    tn_audit('devices.delete', ['id' => $id, 'name' => $existing['name']], true);
    return ['deleted' => $id, 'items' => array_map('tn_device_public', $data['items'])];
}

function tn_action_devices_wake(): array
{
    $id = trim((string)tn_param('id', ''));
    $data = tn_devices_load(true);
    $device = tn_devices_find($data, $id);
    if ($device === null) {
        tn_fail(404, 'not_found', '设备不存在');
    }
    if ((string)$device['mac'] === '') {
        tn_fail(400, 'no_mac', '该设备没有配置 MAC 地址');
    }
    $res = tn_device_wake($device, 'manual');
    return $res;
}

function tn_action_devices_check(): array
{
    $id = trim((string)tn_param('id', ''));
    $res = tn_devices_check_all(false, $id !== '' ? $id : null);
    return [
        'busy' => (bool)$res['busy'],
        'checked' => (int)$res['checked'],
        'updated' => (int)$res['updated'],
        'state' => is_array($res['items'] ?? null) ? $res['items'] : [],
        'lan' => $res['lan'] ?? null,
        'watch' => tn_devices_watch_info(),
        'gateway' => tn_devices_gateway_info(),
        'now' => time(),
    ];
}

function tn_action_devices_scan(): array
{
    return tn_devices_scan();
}

function tn_action_devices_vnc(): array
{
    $id = trim((string)tn_param('id', ''));
    $info = tn_devices_vnc_info($id);
    tn_audit('devices.vnc', ['id' => $id, 'name' => $info['name']], true);
    return $info;
}

function tn_action_devices_power(): array
{
    $id = trim((string)tn_param('id', ''));
    $data = tn_devices_load(true);
    $device = tn_devices_find($data, $id);
    if ($device === null) {
        tn_fail(404, 'not_found', '设备不存在');
    }
    return [
        'device' => tn_device_public($device),
        'configured' => tn_power_configured($device),
        'power' => tn_power_state($device),
    ];
}

function tn_action_devices_power_on(): array
{
    $id = trim((string)tn_param('id', ''));
    $data = tn_devices_load(true);
    $device = tn_devices_find($data, $id);
    if ($device === null) {
        tn_fail(404, 'not_found', '设备不存在');
    }
    if (!tn_power_configured($device)) {
        tn_fail(400, 'no_power', '该设备未配置电源控制');
    }
    $res = tn_power_set($device, true);
    tn_audit('devices.power.on', ['id' => $id, 'name' => $device['name']], (bool)$res['ok']);
    if (!$res['ok']) {
        tn_fail(502, 'power_offline', $res['error'] !== '' ? $res['error'] : '上电失败（HTTP ' . $res['status'] . '）');
    }
    return ['device' => tn_device_public($device), 'result' => $res, 'power' => tn_power_state($device)];
}

function tn_action_devices_power_off(): array
{
    $confirm = (string)tn_param('confirm', '');
    if ($confirm !== 'OFF') {
        tn_fail(400, 'confirm', '请输入 OFF 以确认强制断电');
    }
    $id = trim((string)tn_param('id', ''));
    $data = tn_devices_load(true);
    $device = tn_devices_find($data, $id);
    if ($device === null) {
        tn_fail(404, 'not_found', '设备不存在');
    }
    if (!tn_power_configured($device)) {
        tn_fail(400, 'no_power', '该设备未配置电源控制');
    }
    $res = tn_power_set($device, false);
    tn_audit('devices.power.off', ['id' => $id, 'name' => $device['name']], (bool)$res['ok']);
    if (!$res['ok']) {
        tn_fail(502, 'power_offline', $res['error'] !== '' ? $res['error'] : '断电失败（HTTP ' . $res['status'] . '）');
    }
    return ['device' => tn_device_public($device), 'result' => $res, 'power' => tn_power_state($device)];
}

function tn_action_devices_power_cycle(): array
{
    $confirm = (string)tn_param('confirm', '');
    if ($confirm !== 'FORCE') {
        tn_fail(400, 'confirm', '请输入 FORCE 以确认强制重启');
    }
    $id = trim((string)tn_param('id', ''));
    $data = tn_devices_load(true);
    $device = tn_devices_find($data, $id);
    if ($device === null) {
        tn_fail(404, 'not_found', '设备不存在');
    }
    if (!tn_power_configured($device)) {
        tn_fail(400, 'no_power', '该设备未配置电源控制');
    }
    $offDelay = (int)tn_param('off_delay', 0);
    $res = tn_power_cycle($device, $offDelay > 0 ? $offDelay : null, true, 'manual');
    if (!$res['ok']) {
        tn_fail(502, 'power_cycle_failed', (string)$res['error']);
    }
    return [
        'device' => tn_device_public($device),
        'cycle' => $res,
        'power' => tn_power_state($device),
    ];
}

function tn_action_devices_gateway_restart(): array
{
    $script = TN_FLASH . '/scripts/vnc-gateway.sh';
    if (!is_file($script)) {
        tn_fail(500, 'missing_script', 'VNC 网关脚本不存在');
    }
    [$rc, $out] = tn_cmd(['bash', $script, 'restart'], 20);
    tn_audit('devices.gateway.restart', [], $rc === 0);
    if ($rc !== 0) {
        tn_fail(500, 'gateway', trim($out) !== '' ? trim($out) : 'VNC 网关重启失败');
    }
    return ['gateway' => tn_devices_gateway_info(), 'output' => trim($out)];
}

function tn_action_tailscale_status(): array
{
    return tn_ts_status();
}

function tn_action_tailscale_connect(): array
{
    return tn_ts_connect();
}

function tn_action_tailscale_disconnect(): array
{
    return tn_ts_disconnect();
}

function tn_action_tailscale_enable(): array
{
    $enabled = (string)tn_param('enabled', '0') === '1';
    return tn_ts_enable($enabled);
}

function tn_action_settings_get(): array
{
    $cfg = tn_config();
    $has = trim((string)($cfg['tailscale']['authkey'] ?? '')) !== '';
    $cfg['tailscale']['authkey'] = $has ? '***' : '';
    $cfg['tailscale']['authkey_set'] = $has;
    return ['config' => $cfg, 'chunk_size' => tn_chunk_size()];
}

function tn_action_settings_save(): array
{
    $cfg = tn_config();
    $hostname = trim((string)tn_param('tailscale_hostname', $cfg['tailscale']['hostname'] ?? 'tanknas'));
    if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/', $hostname)) {
        tn_fail(400, 'bad_hostname', '主机名只能包含字母、数字和短横线');
    }
    $cfg['tailscale']['hostname'] = $hostname;
    $authkey = (string)tn_param('tailscale_authkey', '***');
    if ($authkey !== '***') {
        $cfg['tailscale']['authkey'] = trim($authkey);
    }
    $chunk = (int)tn_param('chunk_size', $cfg['files']['chunk_size'] ?? 8388608);
    $cfg['files']['chunk_size'] = max(1048576, min(8388608, $chunk));
    $cfg['files']['thumb_cache_mb'] = max(50, min(4096, (int)tn_param('thumb_cache_mb', $cfg['files']['thumb_cache_mb'] ?? 500)));
    $cfg['share_sizes']['auto_daily'] = (string)tn_param('share_sizes_auto', '1') === '1';
    // 下载中心：ZIP 保留时长与缓存盘容量上限
    $cfg['downloads']['ttl_hours'] = max(1, min(168, (int)tn_param('dl_ttl_hours', $cfg['downloads']['ttl_hours'] ?? 24)));
    $cfg['downloads']['max_gb'] = max(1, min(200, (int)tn_param('dl_max_gb', $cfg['downloads']['max_gb'] ?? 20)));
    if (!tn_config_save($cfg)) {
        tn_fail(500, 'save_failed', '保存设置失败');
    }
    tn_audit('settings.save');
    return ['saved' => true, 'chunk_size' => tn_chunk_size()];
}

function tn_action_dns_repair(): array
{
    $ok = true;
    $current = (string)@file_get_contents('/etc/resolv.conf');
    if (!preg_match('/^\s*nameserver\s+/m', $current)) {
        $ok = @file_put_contents('/etc/resolv.conf', "# TankNAS DNS guard " . date('c') . "\nnameserver 192.168.31.1\nnameserver 223.5.5.5\noptions timeout:2 attempts:2\n") !== false;
    }
    [$rc, $out] = tn_cmd(['getent', 'hosts', 'github.com'], 8);
    tn_audit('dns.repair', [], $ok);
    return ['repaired' => $ok, 'resolvable' => $rc === 0, 'sample' => trim($out)];
}

function tn_action_power(string $mode): array
{
    $confirm = (string)tn_param('confirm', '');
    $expected = $mode === 'reboot' ? 'REBOOT' : 'SHUTDOWN';
    if ($confirm !== $expected) {
        tn_fail(400, 'confirm', '请输入 ' . $expected . ' 以确认');
    }
    $array = tn_array_state();
    if (!empty($array['resync'])) {
        tn_fail(409, 'resync', '阵列正在校验/重建，已阻止电源操作');
    }
    tn_audit('power.' . $mode, []);
    $cmd = $mode === 'reboot' ? '/sbin/reboot' : '/sbin/poweroff';
    @exec('nohup /bin/bash -c ' . escapeshellarg('sleep 2; sync; ' . $cmd) . ' >/dev/null 2>&1 &');
    return ['ok' => true, 'mode' => $mode];
}

function tn_action_diagnostics(): array
{
    $storage = tn_storage();
    $smart = [];
    foreach ($storage['disks'] as $d) {
        if ($d['device'] !== '') {
            $smart[$d['name']] = tn_smart($d['name'], false);
        }
    }
    return [
        'generated' => date('c'),
        'version' => TN_VERSION,
        'system' => tn_system_info(),
        'network' => tn_network_info(),
        'storage' => $storage,
        'smart' => $smart,
        'tailscale' => tn_ts_status(),
        'devices' => [
            'items' => array_map('tn_device_public', tn_devices_load()['items']),
            'state' => tn_devices_state_load()['items'] ?? [],
            'gateway' => tn_devices_gateway_info(),
        ],
        'notifications' => tn_notifications(),
        'audit' => array_slice(tn_audit_log(80)['lines'], 0, 80),
        'syslog' => tn_syslog(120)['lines'],
    ];
}

function tn_action_files_copy_req(): array { return tn_action_files_copy(false); }
function tn_action_files_move_req(): array { return tn_action_files_copy(true); }
function tn_action_docker_start(): array { return tn_action_docker_action('start'); }
function tn_action_docker_stop(): array { return tn_action_docker_action('stop'); }
function tn_action_docker_restart(): array { return tn_action_docker_action('restart'); }
function tn_action_docker_pause(): array { return tn_action_docker_action('pause'); }
function tn_action_docker_unpause(): array { return tn_action_docker_action('unpause'); }
function tn_action_power_reboot(): array { return tn_action_power('reboot'); }
function tn_action_power_shutdown(): array { return tn_action_power('shutdown'); }
function tn_action_health(): array
{
    $storage = tn_storage();
    return tn_health($storage, tn_metrics(), tn_ts_status(), tn_notifications());
}

function tn_action_files_du(): array
{
    $path = tn_safe_path((string)tn_param('path', ''));
    if (!is_dir($path)) {
        throw new RuntimeException('不是目录');
    }
    $job = tn_job_new('du', '计算大小 · ' . basename($path), ['path' => $path]);
    return ['job' => $job];
}

function tn_action_media_status(): array
{
    return tn_media_status();
}

function tn_action_media_scan(): array
{
    $full = (string)tn_param('full', '0') === '1';
    $roots = tn_param('roots', '');
    $opts = ['full' => $full];
    if (is_string($roots) && trim($roots) !== '') {
        $opts['roots'] = array_values(array_filter(array_map('trim', explode(',', $roots))));
    }
    return ['job' => tn_media_start_scan($opts)];
}

function tn_action_media_cancel(): array
{
    $id = (string)tn_param('id', '');
    return ['job' => tn_job_cancel($id)];
}

function tn_action_media_albums(): array
{
    return tn_media_albums();
}

function tn_action_media_items(): array
{
    return tn_media_query_items([
        'kind' => (string)tn_param('kind', 'all'),
        'share' => (string)tn_param('share', ''),
        'dir' => (string)tn_param('dir', ''),
        'q' => (string)tn_param('q', ''),
        'from' => (int)tn_param('from', 0),
        'to' => (int)tn_param('to', 0),
        'cursor' => (string)tn_param('cursor', ''),
        'limit' => (int)tn_param('limit', 120),
        'sort' => (string)tn_param('sort', 'taken_desc'),
    ]);
}

function tn_action_media_item(): array
{
    $path = tn_safe_path((string)tn_param('path', ''));
    $item = tn_media_item($path);
    if ($item === null) {
        tn_fail(404, 'not_found', '媒体不存在');
    }
    return $item;
}

function tn_action_media_refresh(): array
{
    $dir = tn_safe_path((string)tn_param('dir', ''));
    if (!is_dir($dir)) throw new RuntimeException('不是目录');
    if (!str_starts_with($dir, '/mnt/user')) throw new RuntimeException('目录不在媒体库范围');
    $job = tn_media_start_scan(['roots' => [$dir], 'force' => true]);
    return ['job' => $job];
}

function tn_action_media_pregen(): array
{
    $dir = tn_safe_path((string)tn_param('dir', ''));
    if (!is_dir($dir)) {
        throw new RuntimeException('不是目录');
    }
    $tier = tn_media_normalize_tier((string)tn_param('tier', 'card'));
    $limit = max(1, min(5000, (int)tn_param('limit', 300)));
    $job = tn_job_new('media_pregen', '生成缩略图 · ' . basename($dir), [
        'dir' => $dir,
        'tier' => $tier,
        'limit' => $limit,
        'full' => (string)tn_param('full', '0') === '1',
    ]);
    return ['job' => $job];
}

function tn_action_media_tree(): array
{
    return tn_media_tree((string)tn_param('parent', '/mnt/user'));
}

function tn_action_media_breadcrumb(): array
{
    return ['nodes' => tn_media_breadcrumb((string)tn_param('path', '/mnt/user'))];
}

function tn_action_media_folder(): array
{
    return tn_media_folder((string)tn_param('path', '/mnt/user'));
}

function tn_action_media_facets(): array
{
    return tn_media_facets([
        'share' => (string)tn_param('share', ''),
        'dir' => (string)tn_param('dir', ''),
        'kind' => (string)tn_param('kind', 'all'),
        'q' => (string)tn_param('q', ''),
        'year' => (int)tn_param('year', 0),
        'month' => (int)tn_param('month', 0),
    ]);
}

function tn_action_media_poster(): void
{
    tn_video_poster_serve((string)tn_param('path', ''));
}

function tn_action_media_video_probe(): array
{
    $job = tn_job_new('media_video_probe', '探测视频信息', [
        'limit' => max(1, min(10000, (int)tn_param('limit', 5000))),
    ]);
    return ['job' => $job];
}

/* ------------------------------------------------------------------ *
 * 监控回放
 * ------------------------------------------------------------------ */

function tn_action_camera_status(): array
{
    $force = (string)tn_param('force', '') === '1';
    $idx = tn_camera_index($force);
    $cameras = $idx['cameras'] ?? [];
    $roots = [];
    $bases = [];
    $total = 0;
    $free = 0;
    $seenRoot = [];
    foreach (tn_camera_roots() as $r) {
        // 同一个根目录下的两种布局共用一个文件系统，容量只算一次
        $bases[] = $r['base'];
        if (isset($seenRoot[$r['root']])) {
            continue;
        }
        $seenRoot[$r['root']] = true;
        $exists = is_dir($r['root']);
        $t = $exists ? (float)@disk_total_space($r['root']) : 0.0;
        $f = $exists ? (float)@disk_free_space($r['root']) : 0.0;
        $total += $t;
        $free += $f;
        $roots[] = ['root' => $r['root'], 'base' => $r['root'], 'exists' => $exists];
    }
    $list = [];
    $segCount = 0;
    $bytes = 0;
    foreach ($cameras as $id => $c) {
        $segCount += $c['count'];
        $bytes += $c['bytes'];
        $list[] = [
            'id' => $id,
            'name' => tn_camera_name($id),
            'dir' => $c['dir'],
            'count' => $c['count'],
            'bytes' => $c['bytes'],
            'days' => count($c['days'] ?? []),
            'first' => $c['first'],
            'last' => $c['last'],
            'skew' => (int)($c['skew'] ?? 0),
        ];
    }
    usort($list, static fn(array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
    $usedPct = $total > 0 ? round((($total - $free) / $total) * 100, 1) : 0.0;
    return [
        'roots' => $roots,
        'cameras' => $list,
        'pool' => [
            'total' => (int)$total,
            'free' => (int)$free,
            'used' => (int)($total - $free),
            'used_pct' => $usedPct,
        ],
        'segments' => $segCount,
        'bytes' => $bytes,
        'scanned_at' => (int)($idx['scanned_at'] ?? 0),
        'ffmpeg' => tn_video_ffmpeg() !== null,
        'bases' => array_values(array_unique($bases)),
    ];
}

function tn_action_camera_days(): array
{
    $idx = tn_camera_index();
    $only = (string)tn_param('camera', '');
    $cameras = $idx['cameras'] ?? [];
    if ($only !== '' && !isset($cameras[$only])) {
        throw new RuntimeException('未找到该摄像头');
    }
    $days = [];
    foreach ($cameras as $id => $c) {
        if ($only !== '' && $only !== $id) {
            continue;
        }
        foreach (($c['days'] ?? []) as $d => $row) {
            if (!isset($days[$d])) {
                $days[$d] = ['date' => $d, 'count' => 0, 'bytes' => 0, 'first' => 0, 'last' => 0, 'hours' => []];
            }
            $days[$d]['count'] += $row['count'];
            $days[$d]['bytes'] += $row['bytes'];
            $days[$d]['first'] = $days[$d]['first'] === 0 ? $row['first'] : min($days[$d]['first'], $row['first']);
            $days[$d]['last'] = max($days[$d]['last'], $row['last']);
            foreach (array_keys($row['hours'] ?? []) as $h) {
                $days[$d]['hours'][(int)$h] = true;
            }
        }
    }
    krsort($days);
    $out = [];
    foreach ($days as $d => $row) {
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            if (isset($row['hours'][$h])) {
                $hours[] = $h;
            }
        }
        $row['hours'] = $hours;
        $row['coverage'] = (int)round((count($hours) / 24) * 100);
        $out[] = $row;
    }
    return ['camera' => $only, 'days' => $out];
}

function tn_action_camera_segments(): array
{
    $idx = tn_camera_index();
    $only = (string)tn_param('camera', '');
    $date = (string)tn_param('date', '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new RuntimeException('日期格式应为 YYYY-MM-DD');
    }
    $cameras = $idx['cameras'] ?? [];
    if ($only !== '' && !isset($cameras[$only])) {
        throw new RuntimeException('未找到该摄像头');
    }
    $segs = tn_camera_day_segments($cameras, $idx['dirs'] ?? [], $only, $date);

    // ETag：目录状态没变就 304，让 30 秒一次的自动刷新不重复搬几百 KB。
    // 正在写入的那天额外带上 30 秒时间片，保证录制中的大小/时长能刷新。
    $dirs = $idx['dirs'] ?? [];
    $sig = tn_camera_day_signature($dirs, $only, $date);
    $recording = false;
    foreach ($dirs as $info) {
        if (($only === '' || ($info['cam'] ?? '') === $only)
            && ($info['date'] ?? '') === $date
            && (time() - (int)($info['mtime'] ?? 0)) < 900) {
            $recording = true;
            break;
        }
    }
    if ($recording) {
        $sig .= ':' . intdiv(time(), 30);
    }
    $etag = 'W/"' . $sig . '"';
    $inm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($inm !== '' && $inm === $etag) {
        if (!headers_sent()) {
            http_response_code(304);
            header('ETag: ' . $etag);
            header('Cache-Control: no-store');
        }
        exit;
    }
    if (!headers_sent()) {
        header('ETag: ' . $etag);
        // 允许浏览器存下来，下次带 If-None-Match 复验
        tn_cache_control('private, no-cache');
    }

    return ['camera' => $only, 'date' => $date, 'segments' => $segs, 'count' => count($segs)];
}

function tn_action_camera_stream(): void
{
    $p = tn_camera_guard((string)tn_param('path', ''));
    if (!is_file($p)) {
        throw new RuntimeException('不是文件');
    }
    tn_output_file($p, basename($p), (string)tn_param('download', '') === '1');
}

function tn_action_camera_thumb(): void
{
    tn_camera_serve_thumb(tn_camera_guard((string)tn_param('path', '')));
}

function tn_action_camera_scan(): array
{
    $idx = tn_camera_index(true);
    $cameras = $idx['cameras'] ?? [];
    $count = 0;
    $bytes = 0;
    foreach ($cameras as $c) {
        $count += $c['count'];
        $bytes += $c['bytes'];
    }
    return ['cameras' => count($cameras), 'segments' => $count, 'bytes' => $bytes, 'scanned_at' => $idx['scanned_at']];
}

function tn_action_camera_rename(): array
{
    $id = (string)tn_param('camera', '');
    $name = trim((string)tn_param('name', ''));
    if ($id === '') {
        throw new RuntimeException('缺少摄像头');
    }
    if (mb_strlen($name) > 40) {
        throw new RuntimeException('名称过长（最多 40 字）');
    }
    $cfg = tn_config();
    if (!isset($cfg['camera']) || !is_array($cfg['camera'])) {
        $cfg['camera'] = [];
    }
    if (!isset($cfg['camera']['names']) || !is_array($cfg['camera']['names'])) {
        $cfg['camera']['names'] = [];
    }
    if ($name === '') {
        unset($cfg['camera']['names'][$id]);
    } else {
        $cfg['camera']['names'][$id] = $name;
    }
    if (!tn_config_save($cfg)) {
        throw new RuntimeException('保存配置失败');
    }
    return ['camera' => $id, 'name' => $name !== '' ? $name : $id];
}

function tn_action_camera_delete(): array
{
    $idx = tn_camera_index();
    $id = (string)tn_param('camera', '');
    $date = (string)tn_param('date', '');
    $file = (string)tn_param('path', '');
    $cameras = $idx['cameras'] ?? [];

    // 单段删除
    if ($file !== '') {
        $removed = tn_camera_rm_rf($file);
        tn_camera_index(true);
        return ['removed' => $removed, 'scope' => 'segment'];
    }

    if ($id === '') {
        throw new RuntimeException('缺少摄像头');
    }
    if (!isset($cameras[$id])) {
        throw new RuntimeException('未找到该摄像头');
    }
    $dir = $cameras[$id]['dir'];

    // 整天删除
    if ($date !== '') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new RuntimeException('日期格式应为 YYYY-MM-DD');
        }
        // 兼容 <日期>/ 与 <日期><小时>/ 两种命名：按前缀匹配目录
        $digits = substr($date, 0, 4) . substr($date, 5, 2) . substr($date, 8, 2);
        $targets = [];
        foreach (@scandir($dir) ?: [] as $e) {
            if (str_starts_with($e, $digits) && is_dir($dir . '/' . $e)) {
                $targets[] = $dir . '/' . $e;
            }
        }
        if (!$targets) {
            // 没有日期子目录时按片段逐个删
            $daySegs = tn_camera_day_segments($cameras, $idx['dirs'] ?? [], $id, $date);
            foreach ($daySegs as $s) {
                $targets[] = $s['path'];
            }
        }
        $removed = 0;
        foreach ($targets as $t) {
            $removed += tn_camera_rm_rf($t);
        }
        tn_camera_index(true);
        return ['removed' => $removed, 'scope' => 'day', 'date' => $date];
    }

    // 整个摄像头
    $removed = tn_camera_rm_rf($dir);
    tn_camera_index(true);
    return ['removed' => $removed, 'scope' => 'camera', 'camera' => $id];
}

/** 摄像头整天打包计划：录像路径、字节数、默认文件名与标题。 */
function tn_camera_zip_plan(string $only, string $date): array
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new RuntimeException('日期格式应为 YYYY-MM-DD');
    }
    $idx = tn_camera_index();
    $cameras = $idx['cameras'] ?? [];
    if ($only !== '' && !isset($cameras[$only])) {
        throw new RuntimeException('未找到该摄像头');
    }
    $segs = tn_camera_day_segments($cameras, $idx['dirs'] ?? [], $only, $date);
    if (!$segs) {
        throw new RuntimeException('当天没有录像');
    }
    $paths = [];
    $bytes = 0;
    foreach ($segs as $s) {
        $paths[] = $s['path'];
        $bytes += (int)$s['size'];
    }
    $label = $only !== '' ? tn_camera_name($only) : 'all';
    $label = trim((string)preg_replace('/[^\p{L}\p{N}._-]+/u', '-', $label), '-') ?: 'camera';
    $cameraName = $only !== '' ? tn_camera_name($only) : '全部摄像头';
    return [
        'paths' => $paths,
        'count' => count($paths),
        'bytes' => $bytes,
        'name' => 'camera-' . $label . '-' . $date . '.zip',
        'source' => $cameraName . ' · ' . $date,
        'title' => '打包 ' . count($paths) . ' 段录像 · ' . $date,
    ];
}

function tn_action_camera_zip(): array
{
    $only = (string)tn_param('camera', '');
    $date = (string)tn_param('date', '');
    $plan = tn_camera_zip_plan($only, $date);
    $auto = (string)tn_param('auto', '0') === '1';
    $force = (string)tn_param('force', '0') === '1';
    $sig = tn_dl_sig_camera($only, $date);
    $fp = sha1((string)json_encode([$plan['count'], $plan['bytes']]));

    // 同一机位 + 同一日期重复点击：复用进行中/已生成的包，不再重新打包
    tn_dl_sync();
    tn_dl_reap();
    if (!$force) {
        $hit = tn_dl_find_sig($sig, $fp);
        if ($hit !== null) {
            $resp = tn_dl_reuse($hit);
            $resp['count'] = $plan['count'];
            $resp['bytes'] = $plan['bytes'];
            return $resp;
        }
    }

    // 录像本身是压缩过的，用 store 模式只打包不重压
    $params = ['paths' => $plan['paths'], 'mode' => 'store', 'name' => $plan['name']];
    $job = tn_job_new('zip', $plan['title'], $params + ['auto' => $auto ? 1 : 0, 'source' => $plan['source']]);
    $entry = tn_dl_register($job, [
        'kind' => 'camera',
        'name' => $plan['name'],
        'source' => $plan['source'],
        'count' => $plan['count'],
        'bytes' => $plan['bytes'],
        'sig' => $sig,
        'fp' => $fp,
        'auto' => $auto ? 1 : 0,
        'params' => ['camera' => $only, 'date' => $date],
    ]);
    return [
        'job' => $job,
        'entry' => tn_dl_out($entry),
        'count' => $plan['count'],
        'bytes' => $plan['bytes'],
    ];
}

/**
 * 两轨播放：
 *   开发机在线 -> 转码成 H.264 边转边播（任何浏览器可看）
 *   开发机离线 -> 直出原始 HEVC（消费端自己解）
 */
function tn_action_camera_play(): void
{
    $p = tn_camera_guard((string)tn_param('path', ''));
    if (!is_file($p)) {
        throw new RuntimeException('不是文件');
    }
    $quality = max(360, min(2160, (int)tn_param('q', 1080)));
    $offset = max(0, (int)tn_param('t', 0));

    if (tn_camera_transcoder_up() && tn_camera_relay_transcode($p, $quality, $offset)) {
        exit;
    }
    // 回退：原始文件直出（浏览器支持 HEVC 就能播，否则下载）
    tn_output_file($p, basename($p), (string)tn_param('download', '') === '1');
}
