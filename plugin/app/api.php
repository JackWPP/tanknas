<?php
/**
 * TankNAS single API endpoint.
 * GET for reads, POST for mutations (Unraid enforces the global CSRF token).
 */
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/actions.php';

/**
 * Lazily load only the libs a route needs. This PHP build has no OPcache, so
 * every request otherwise re-parses ~350 KB of libs. Libs are self-contained
 * (each require_once's its cross-lib deps), so loading a subset is safe.
 */
function tn_require_libs(array $names): void
{
    foreach ($names as $n) {
        require_once __DIR__ . '/lib/' . $n . '.php';
    }
}
$tnAllLibs = ['metrics', 'storage', 'users', 'docker', 'exif', 'media', 'media_index', 'media_video', 'camera', 'files', 'jobs', 'downloads', 'logs', 'notifications', 'system', 'devices', 'tailscale', 'health', 'cloud', 'campus'];
$tnMedia = ['media', 'media_index', 'media_video'];
$routeLibs = [
    'bootstrap' => ['files', 'system'],
    'dashboard' => ['metrics', 'storage', 'system', 'docker', 'devices', 'logs', 'notifications', 'tailscale', 'health'],
    'metrics' => ['metrics'],
    'health' => ['storage', 'metrics', 'tailscale', 'notifications', 'health'],
    'storage' => ['storage', 'docker'],
    'smart' => ['storage'],
    'shares.refresh' => ['jobs'],
    'files.roots' => ['files'],
    'files.list' => ['files'],
    'files.stat' => ['files'],
    'files.search' => ['files'],
    'files.preview' => ['files'],
    'files.thumb' => ['media'],
    'files.raw' => ['files'],
    'files.download' => ['files'],
    'files.mkdir' => ['files'],
    'files.rename' => ['files'],
    'files.delete' => ['files', 'jobs'],
    'files.copy' => ['files', 'jobs'],
    'files.move' => ['files', 'jobs'],
    'files.zip' => ['files', 'jobs', 'downloads'],
    'files.unzip' => ['files', 'jobs'],
    'files.upload' => ['files'],
    'files.upload.status' => ['files'],
    'files.du' => ['files', 'jobs'],
    'media.status' => $tnMedia,
    'media.scan' => $tnMedia,
    'media.scan.cancel' => $tnMedia,
    'media.albums' => $tnMedia,
    'media.items' => $tnMedia,
    'media.tree' => $tnMedia,
    'media.breadcrumb' => $tnMedia,
    'media.folder' => $tnMedia,
    'media.facets' => $tnMedia,
    'media.poster' => $tnMedia,
    'media.video_probe' => $tnMedia,
    'media.item' => $tnMedia,
    'media.refresh' => $tnMedia,
    'media.pregen' => $tnMedia,
    'camera.status' => ['camera', 'jobs', 'downloads'],
    'camera.days' => ['camera'],
    'camera.segments' => ['camera'],
    'camera.stream' => ['camera'],
    'camera.thumb' => ['camera'],
    'camera.scan' => ['camera'],
    'camera.rename' => ['camera'],
    'camera.delete' => ['camera'],
    'camera.zip' => ['camera', 'jobs', 'downloads'],
    'camera.play' => ['camera'],
    'jobs.list' => ['jobs'],
    'jobs.status' => ['jobs'],
    'jobs.cancel' => ['jobs'],
    'jobs.download' => ['jobs', 'downloads'],
    'downloads.list' => ['downloads'],
    'downloads.status' => ['downloads'],
    'downloads.download' => ['downloads'],
    'downloads.cancel' => ['downloads', 'jobs'],
    'downloads.delete' => ['downloads', 'jobs'],
    'downloads.clear' => ['downloads'],
    'downloads.retry' => ['downloads', 'jobs', 'files', 'camera'],
    'docker.list' => ['docker'],
    'docker.stats' => ['docker'],
    'docker.inspect' => ['docker'],
    'docker.logs' => ['docker'],
    'docker.start' => ['docker'],
    'docker.stop' => ['docker'],
    'docker.restart' => ['docker'],
    'docker.pause' => ['docker'],
    'docker.unpause' => ['docker'],
    'users' => ['users'],
    'logs.syslog' => ['logs'],
    'logs.audit' => ['logs'],
    'notifications' => ['notifications'],
    'notifications.read' => ['notifications'],
    'tasks' => ['system'],
    'system.info' => ['system'],
    'network' => ['system', 'tailscale'],
    'devices.list' => ['devices'],
    'devices.save' => ['devices'],
    'devices.delete' => ['devices'],
    'devices.wake' => ['devices'],
    'devices.check' => ['devices'],
    'devices.scan' => ['devices'],
    'devices.vnc' => ['devices'],
    'devices.power' => ['devices'],
    'devices.power.on' => ['devices'],
    'devices.power.off' => ['devices'],
    'devices.power.cycle' => ['devices'],
    'devices.gateway.restart' => ['devices'],
    'tailscale.status' => ['tailscale'],
    'tailscale.connect' => ['tailscale'],
    'tailscale.disconnect' => ['tailscale'],
    'tailscale.enable' => ['tailscale'],
    'settings.get' => [],
    'settings.save' => [],
    'dns.repair' => [],
    'power.reboot' => [],
    'power.shutdown' => [],
    'diagnostics' => ['storage', 'system', 'tailscale', 'devices', 'notifications', 'logs'],
    'cloud.status' => ['cloud'],
    'cloud.config.save' => ['cloud'],
    'cloud.run' => ['cloud'],
    'cloud.log' => ['cloud'],
    'cloud.remote' => ['cloud'],
    'campus.status' => ['campus'],
    'campus.login' => ['campus'],
    'campus.logout' => ['campus'],
    'campus.monitor' => ['campus'],
    'campus.accounts.save' => ['campus'],
    'campus.config.save' => ['campus'],
    'campus.log' => ['campus'],
];

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$head = ($method === 'HEAD');
if ($head) {
    // HEAD 复用 GET 的路由语义；响应体由 Web 服务器按 HEAD 规范丢弃
    $method = 'GET';
}
if ($method === 'POST') {
    tn_check_origin();
    $h = (string)($_SERVER['HTTP_X_TN_CSRF'] ?? '');
    if ($h !== '' && tn_csrf() !== '' && !hash_equals(tn_csrf(), $h)) {
        tn_fail(403, 'csrf', 'CSRF 校验失败');
    }
}

$routes = [
    'bootstrap' => ['GET', 'tn_action_bootstrap', false, false],
    'dashboard' => ['GET', 'tn_action_dashboard', false, false],
    'metrics' => ['GET', 'tn_action_metrics', false, false],
    'health' => ['GET', 'tn_action_health', false, false],
    'storage' => ['GET', 'tn_action_storage', false, false],
    'smart' => ['GET', 'tn_action_smart', false, false],
    'shares.refresh' => ['POST', 'tn_action_shares_refresh', true, false],
    'files.roots' => ['GET', 'tn_action_files_roots', false, false],
    'files.list' => ['GET', 'tn_action_files_list', false, false],
    'files.stat' => ['GET', 'tn_action_files_stat', false, false],
    'files.search' => ['GET', 'tn_action_files_search', false, false],
    'files.preview' => ['GET', 'tn_action_files_preview', false, false],
    'files.thumb' => ['GET', 'tn_action_files_thumb', false, true],
    'files.raw' => ['GET', 'tn_action_files_raw', false, true],
    'files.download' => ['GET', 'tn_action_files_download', false, true],
    'files.mkdir' => ['POST', 'tn_action_files_mkdir', true, false],
    'files.rename' => ['POST', 'tn_action_files_rename', true, false],
    'files.delete' => ['POST', 'tn_action_files_delete', true, false],
    'files.copy' => ['POST', 'tn_action_files_copy_req', true, false],
    'files.move' => ['POST', 'tn_action_files_move_req', true, false],
    'files.zip' => ['POST', 'tn_action_files_zip', true, false],
    'files.unzip' => ['POST', 'tn_action_files_unzip', true, false],
    'files.upload' => ['POST', 'tn_action_files_upload', true, false],
    'files.upload.status' => ['GET', 'tn_action_files_upload_status', false, false],
    'files.du' => ['POST', 'tn_action_files_du', true, false],
    'media.status' => ['GET', 'tn_action_media_status', false, false],
    'media.scan' => ['POST', 'tn_action_media_scan', true, false],
    'media.scan.cancel' => ['POST', 'tn_action_media_cancel', true, false],
    'media.albums' => ['GET', 'tn_action_media_albums', false, false],
    'media.items' => ['GET', 'tn_action_media_items', false, false],
    'media.tree' => ['GET', 'tn_action_media_tree', false, false],
    'media.breadcrumb' => ['GET', 'tn_action_media_breadcrumb', false, false],
    'media.folder' => ['GET', 'tn_action_media_folder', false, false],
    'media.facets' => ['GET', 'tn_action_media_facets', false, false],
    'media.poster' => ['GET', 'tn_action_media_poster', false, true],
    'media.video_probe' => ['POST', 'tn_action_media_video_probe', true, false],
    'media.item' => ['GET', 'tn_action_media_item', false, false],
    'media.refresh' => ['POST', 'tn_action_media_refresh', true, false],
    'media.pregen' => ['POST', 'tn_action_media_pregen', true, false],
    'camera.status' => ['GET', 'tn_action_camera_status', false, false],
    'camera.days' => ['GET', 'tn_action_camera_days', false, false],
    'camera.segments' => ['GET', 'tn_action_camera_segments', false, false],
    'camera.stream' => ['GET', 'tn_action_camera_stream', false, true],
    'camera.thumb' => ['GET', 'tn_action_camera_thumb', false, true],
    'camera.scan' => ['POST', 'tn_action_camera_scan', true, false],
    'camera.rename' => ['POST', 'tn_action_camera_rename', true, false],
    'camera.delete' => ['POST', 'tn_action_camera_delete', true, false],
    'camera.zip' => ['POST', 'tn_action_camera_zip', true, false],
    'camera.play' => ['GET', 'tn_action_camera_play', false, true],
    'jobs.list' => ['GET', 'tn_action_jobs_list', false, false],
    'jobs.status' => ['GET', 'tn_action_jobs_status', false, false],
    'jobs.cancel' => ['POST', 'tn_action_jobs_cancel', true, false],
    'jobs.download' => ['GET', 'tn_action_jobs_download', false, true],
    'downloads.list' => ['GET', 'tn_action_downloads_list', false, false],
    'downloads.status' => ['GET', 'tn_action_downloads_status', false, false],
    'downloads.download' => ['GET', 'tn_action_downloads_download', false, true],
    'downloads.cancel' => ['POST', 'tn_action_downloads_cancel', true, false],
    'downloads.delete' => ['POST', 'tn_action_downloads_delete', true, false],
    'downloads.clear' => ['POST', 'tn_action_downloads_clear', true, false],
    'downloads.retry' => ['POST', 'tn_action_downloads_retry', true, false],
    'docker.list' => ['GET', 'tn_action_docker_list', false, false],
    'docker.stats' => ['GET', 'tn_action_docker_stats', false, false],
    'docker.inspect' => ['GET', 'tn_action_docker_inspect', false, false],
    'docker.logs' => ['GET', 'tn_action_docker_logs', false, false],
    'docker.start' => ['POST', 'tn_action_docker_start', true, false],
    'docker.stop' => ['POST', 'tn_action_docker_stop', true, false],
    'docker.restart' => ['POST', 'tn_action_docker_restart', true, false],
    'docker.pause' => ['POST', 'tn_action_docker_pause', true, false],
    'docker.unpause' => ['POST', 'tn_action_docker_unpause', true, false],
    'users' => ['GET', 'tn_action_users', false, false],
    'logs.syslog' => ['GET', 'tn_action_logs_syslog', false, false],
    'logs.audit' => ['GET', 'tn_action_logs_audit', false, false],
    'notifications' => ['GET', 'tn_action_notifications', false, false],
    'notifications.read' => ['POST', 'tn_action_notifications_read', true, false],
    'tasks' => ['GET', 'tn_action_tasks', false, false],
    'system.info' => ['GET', 'tn_action_system_info', false, false],
    'network' => ['GET', 'tn_action_network', false, false],
    'devices.list' => ['GET', 'tn_action_devices_list', false, false],
    'devices.save' => ['POST', 'tn_action_devices_save', true, false],
    'devices.delete' => ['POST', 'tn_action_devices_delete', true, false],
    'devices.wake' => ['POST', 'tn_action_devices_wake', true, false],
    'devices.check' => ['POST', 'tn_action_devices_check', true, false],
    'devices.scan' => ['POST', 'tn_action_devices_scan', true, false],
    'devices.vnc' => ['GET', 'tn_action_devices_vnc', false, false],
    'devices.power' => ['GET', 'tn_action_devices_power', false, false],
    'devices.power.on' => ['POST', 'tn_action_devices_power_on', true, false],
    'devices.power.off' => ['POST', 'tn_action_devices_power_off', true, false],
    'devices.power.cycle' => ['POST', 'tn_action_devices_power_cycle', true, false],
    'devices.gateway.restart' => ['POST', 'tn_action_devices_gateway_restart', true, false],
    'tailscale.status' => ['GET', 'tn_action_tailscale_status', false, false],
    'tailscale.connect' => ['POST', 'tn_action_tailscale_connect', true, false],
    'tailscale.disconnect' => ['POST', 'tn_action_tailscale_disconnect', true, false],
    'tailscale.enable' => ['POST', 'tn_action_tailscale_enable', true, false],
    'settings.get' => ['GET', 'tn_action_settings_get', false, false],
    'settings.save' => ['POST', 'tn_action_settings_save', true, false],
    'dns.repair' => ['POST', 'tn_action_dns_repair', true, false],
    'power.reboot' => ['POST', 'tn_action_power_reboot', true, false],
    'power.shutdown' => ['POST', 'tn_action_power_shutdown', true, false],
    'diagnostics' => ['GET', 'tn_action_diagnostics', false, false],
    'cloud.status' => ['GET', 'tn_action_cloud_status', false, false],
    'cloud.config.save' => ['POST', 'tn_action_cloud_config_save', true, false],
    'cloud.run' => ['POST', 'tn_action_cloud_run', true, false],
    'cloud.log' => ['GET', 'tn_action_cloud_log', false, false],
    'cloud.remote' => ['GET', 'tn_action_cloud_remote', false, false],
    'campus.status' => ['GET', 'tn_action_campus_status', false, false],
    'campus.login' => ['POST', 'tn_action_campus_login', true, false],
    'campus.logout' => ['POST', 'tn_action_campus_logout', true, false],
    'campus.monitor' => ['POST', 'tn_action_campus_monitor', true, false],
    'campus.accounts.save' => ['POST', 'tn_action_campus_accounts_save', true, false],
    'campus.config.save' => ['POST', 'tn_action_campus_config_save', true, false],
    'campus.log' => ['GET', 'tn_action_campus_log', false, false],
];

$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');

tn_require_auth();

$def = $routes[$action] ?? null;
if ($def === null) {
    tn_fail(404, 'unknown_action', '未知接口: ' . $action);
}
[$wantMethod, $fn, $adminOnly, $stream] = $def;
if ($method !== $wantMethod) {
    tn_fail(405, 'method_not_allowed', '该接口需要 ' . $wantMethod);
}
if ($adminOnly) {
    tn_require_root();
}
tn_require_libs($routeLibs[$action] ?? $tnAllLibs);
try {
    if ($stream) {
        $fn();
        exit;
    }
    $data = $fn();
    tn_ok($data);
} catch (RuntimeException $e) {
    error_log('[tanknas] ' . $action . ': ' . $e->getMessage());
    tn_fail(400, 'error', $e->getMessage());
} catch (Throwable $e) {
    error_log('[tanknas] ' . $action . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    tn_fail(500, 'server_error', '服务器错误: ' . $e->getMessage());
}
