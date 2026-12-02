<?php
/**
 * Background job worker (CLI). Spawned by tn_job_new().
 * Usage: php worker.php <job-id>
 */
declare(strict_types=1);

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/files.php';
require __DIR__ . '/../lib/jobs.php';
require __DIR__ . '/../lib/storage.php';
require_once __DIR__ . '/../lib/exif.php';
require_once __DIR__ . '/../lib/media.php';
require_once __DIR__ . '/../lib/media_index.php';
require_once __DIR__ . '/../lib/media_video.php';

$id = (string)($argv[1] ?? '');
if (!tn_job_id_ok($id)) {
    fwrite(STDERR, "bad job id\n");
    exit(2);
}
$spec = tn_job_read_spec($id);
if (!is_array($spec)) {
    fwrite(STDERR, "job spec missing\n");
    exit(2);
}

@set_time_limit(0);
@ignore_user_abort(true);
$type = (string)($spec['type'] ?? '');
$params = is_array($spec['params'] ?? null) ? $spec['params'] : [];

// Terminal-status guard: never resurrect a cancelled/done/already-running job.
$st0 = tn_job_read($id);
if (!is_array($st0) || ($st0['status'] ?? '') !== 'queued') {
    exit(0);
}

// Heavy IO jobs acquire one of 2 global slots (flock held for process lifetime;
// OS releases on any exit incl. SIGKILL/OOM). No free slot -> stay queued.
$slotFp = null;
if (tn_job_heavy($type)) {
    $slotDir = tn_job_slot_dir();
    for ($i = 0; $i < 2; $i++) {
        $fp = @fopen($slotDir . '/job' . $i . '.lock', 'c+');
        if ($fp && @flock($fp, LOCK_EX | LOCK_NB)) {
            $slotFp = $fp;
            break;
        }
        if ($fp) {
            fclose($fp);
        }
    }
    if ($slotFp === null) {
        exit(0);
    }
}

// Claim under lock; exactly one worker wins even if dispatched twice.
$claimed = tn_job_claim($id);
if (!$claimed) {
    if ($slotFp) {
        @flock($slotFp, LOCK_UN);
        fclose($slotFp);
    }
    exit(0);
}
// Release slot + wake the next queued job on ANY exit (done/cancelled/error/fatal).
register_shutdown_function(function () use ($slotFp, $claimed): void {
    if ($slotFp) {
        @flock($slotFp, LOCK_UN);
        fclose($slotFp);
    }
    if ($claimed) {
        try {
            tn_job_dispatch();
        } catch (Throwable $e) {
            error_log('[tanknas worker] dispatch: ' . $e->getMessage());
        }
    }
});

$lastTick = 0.0;
$progress = function (int $done, int $total, string $message = '') use ($id, &$lastTick): void {
    $now = microtime(true);
    if ($now - $lastTick < 0.6 && ($total <= 0 || $done < $total)) {
        return;
    }
    $lastTick = $now;
    $pct = $total > 0 ? (int)min(100, floor($done / $total * 100)) : 0;
    tn_job_update($id, [
        'progress' => $pct,
        'done' => $done,
        'total' => $total,
        'message' => $message !== '' ? $message : ('处理中 ' . $done . '/' . $total),
    ]);
};
$cancelled = function () use ($id): bool {
    return tn_job_is_cancelled($id);
};
/**
 * ZIP 任务进入终态后把结果补记到下载中心注册表。
 * 必须晚于 tn_job_update() 调用；这里的任何异常都不能影响任务本身。
 */
$syncDownloads = function () use ($id, $type): void {
    if ($type !== 'zip') {
        return;
    }
    try {
        require_once __DIR__ . '/../lib/downloads.php';
        tn_dl_sync($id);
        tn_dl_reap();
    } catch (Throwable $e) {
        error_log('[tanknas worker] downloads sync: ' . $e->getMessage());
    }
};

try {
    $result = [];
    switch ($type) {
        case 'delete':
            $paths = array_values(array_filter((array)($params['paths'] ?? []), 'is_string'));
            foreach ($paths as $p) {
                $safe = tn_safe_entry($p, true);
                $root = tn_root_for($safe);
                if ($root !== null && $safe === $root['path']) {
                    throw new RuntimeException('不能删除根目录');
                }
            }
            $n = tn_fs_delete($paths, $progress, $cancelled);
            $result = ['deleted' => $n];
            break;

        case 'copy':
        case 'move':
            $pairs = [];
            foreach ((array)($params['pairs'] ?? []) as $pair) {
                if (!is_array($pair) || count($pair) !== 2) {
                    throw new RuntimeException('任务参数损坏');
                }
                $src = tn_safe_entry((string)$pair[0], true);
                $dst = tn_safe_entry((string)$pair[1], true);
                if (!tn_root_for($dst)) {
                    throw new RuntimeException('目标路径非法');
                }
                $pairs[] = [$src, $dst];
            }
            if (!$pairs) {
                throw new RuntimeException('没有可操作的文件');
            }
            $n = tn_fs_copy_pairs($pairs, $type === 'move', $progress, $cancelled);
            $result = ['processed' => $n, 'pairs' => count($pairs)];
            break;

        case 'zip':
            $paths = array_values(array_filter((array)($params['paths'] ?? []), 'is_string'));
            if (!$paths) {
                throw new RuntimeException('没有可压缩的文件');
            }
            foreach ($paths as $p) {
                tn_safe_entry($p, true);
            }
            $mode = (string)($params['mode'] ?? 'store');
            if (!in_array($mode, ['store', 'auto', 'deflate'], true)) $mode = 'store';
            $dest = tn_zip_path($id);
            @mkdir(dirname($dest), 0777, true);
            $n = tn_fs_zip($paths, $dest, $progress, $cancelled, $mode);
            $result = [
                'file' => $dest,
                'size' => (int)@filesize($dest),
                'entries' => $n,
                'download_name' => (string)($params['name'] ?? ('TankNAS-' . date('Ymd-Hi') . '.zip')),
                'mode' => $mode,
            ];
            break;

        case 'unzip':
            $archive = tn_safe_entry((string)($params['archive'] ?? ''), true);
            $dest = (string)($params['dest'] ?? '');
            $safeDest = tn_safe_path($dest, true, true);
            $n = tn_fs_unzip($archive, $safeDest, $progress, $cancelled);
            $result = ['dest' => $safeDest, 'entries' => $n];
            break;

        case 'du':
            $path = tn_safe_path((string)($params['path'] ?? ''));
            $bytes = tn_du($path);
            $result = ['path' => $path, 'bytes' => $bytes];
            break;

        case 'media_scan':
            $stats = tn_media_scan_worker($id, $params, $progress, $cancelled);
            $result = $stats;
            break;

        case 'media_video_probe':
            $stats = tn_video_probe_worker($id, $params, $progress, $cancelled);
            $result = $stats;
            break;

        case 'media_pregen':
            $stats = tn_media_pregen_worker($id, $params, $progress, $cancelled);
            $result = $stats;
            break;

        case 'cloud_backup':
            $script = TN_FLASH . '/scripts/cloud-backup.sh';
            if (!is_file($script)) {
                throw new RuntimeException('备份脚本不存在');
            }
            tn_job_update($id, ['message' => '备份进行中（详见日志）']);
            // 手动触发：即使自动备份停用（ENABLED=0）也强制跑一次。
            [$rc, $out] = tn_cmd(['bash', '-c', 'TN_CLOUD_FORCE=1 exec bash ' . escapeshellarg($script)], 86400);
            $st = tn_read_json(TN_LOG . '/cloud-backup.status.json') ?? [];
            $result = [
                'rc' => $rc,
                'ok' => !empty($st['ok']),
                'message' => (string)($st['message'] ?? ''),
                'remote' => (string)($st['remote'] ?? ''),
            ];
            if (empty($st['ok'])) {
                throw new RuntimeException('备份失败: ' . ((string)($st['message'] ?? '') ?: trim($out)));
            }
            break;

        case 'share_sizes':
            $script = TN_FLASH . '/scripts/share-sizes.sh';
            if (!is_file($script)) {
                throw new RuntimeException('统计脚本不存在');
            }
            tn_job_update($id, ['message' => '正在统计共享容量（可能需要几分钟）']);
            [$rc, $out] = tn_cmd(['bash', $script], 3600);
            $data = tn_read_json(TN_TMP . '/share-sizes.json');
            if ($rc !== 0 || !is_array($data)) {
                throw new RuntimeException('统计失败: ' . trim($out));
            }
            $result = ['shares' => count($data['sizes'] ?? []), 'ts' => (int)($data['ts'] ?? 0), 'duration' => (int)($data['duration'] ?? 0)];
            break;

        default:
            throw new RuntimeException('未知任务类型: ' . $type);
    }

    if (tn_job_is_cancelled($id)) {
        tn_job_update($id, ['status' => 'cancelled', 'message' => '已取消', 'finished' => time()]);
        $syncDownloads();
        exit(0);
    }
    tn_job_update($id, [
        'status' => 'done',
        'progress' => 100,
        'message' => '完成',
        'finished' => time(),
        'result' => $result,
    ]);
    $syncDownloads();
    tn_audit('job.done', ['id' => $id, 'type' => $type, 'result' => $result]);
} catch (Throwable $e) {
    if (str_contains($e->getMessage(), '任务已取消')) {
        tn_job_update($id, ['status' => 'cancelled', 'message' => '已取消', 'finished' => time()]);
        $syncDownloads();
        exit(0);
    }
    error_log('[tanknas worker] ' . $type . ': ' . $e->getMessage());
    tn_job_update($id, [
        'status' => 'error',
        'message' => '失败: ' . $e->getMessage(),
        'error' => $e->getMessage(),
        'finished' => time(),
    ]);
    $syncDownloads();
    exit(1);
}
