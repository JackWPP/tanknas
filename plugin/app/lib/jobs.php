<?php
/** Background job registry + worker spawning. */
declare(strict_types=1);

function tn_job_id_ok(string $id): bool
{
    return (bool)preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/', $id);
}

function tn_job_state_path(string $id): string
{
    return TN_TMP . '/jobs/' . $id . '.json';
}

function tn_job_spec_path(string $id): string
{
    return TN_TMP . '/jobs/' . $id . '.spec.json';
}

function tn_job_read(string $id): ?array
{
    if (!tn_job_id_ok($id)) {
        return null;
    }
    return tn_read_json_shared(tn_job_state_path($id));
}

function tn_job_read_spec(string $id): ?array
{
    if (!tn_job_id_ok($id)) {
        return null;
    }
    return tn_read_json_shared(tn_job_spec_path($id));
}

function tn_job_update(string $id, array $patch): ?array
{
    if (!tn_job_id_ok($id)) {
        return null;
    }
    $path = tn_job_state_path($id);
    $fp = @fopen($path, 'c+');
    if (!$fp) {
        return null;
    }
    if (!@flock($fp, LOCK_EX)) {
        fclose($fp);
        return null;
    }
    $raw = stream_get_contents($fp);
    $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
    if (!is_array($state)) {
        $state = [];
    }
    $state = array_merge($state, $patch, ['updated' => time()]);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    fflush($fp);
    @flock($fp, LOCK_UN);
    fclose($fp);
    @chmod($path, 0600);
    return $state;
}

function tn_job_is_cancelled(string $id): bool
{
    $st = tn_job_read($id);
    return is_array($st) && ($st['status'] ?? '') === 'cancelled';
}

/** Heavy IO job types subject to the global concurrency cap (2 slots). */
function tn_job_heavy(string $type): bool
{
    return in_array($type, ['zip', 'copy', 'move', 'delete', 'unzip', 'du', 'media_pregen'], true);
}

function tn_job_slot_dir(): string
{
    $dir = TN_TMP . '/locks';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    return $dir;
}

function tn_job_spawn(string $id): void
{
    $worker = TN_APP . '/jobs/worker.php';
    $log = TN_TMP . '/jobs/' . $id . '.log';
    $cmd = '/usr/bin/php -d auto_prepend_file= -d max_execution_time=0 -d display_errors=0 '
        . escapeshellarg($worker) . ' ' . escapeshellarg($id)
        . ' >> ' . escapeshellarg($log) . ' 2>&1 &';
    @exec('nohup /bin/sh -c ' . escapeshellarg($cmd) . ' >/dev/null 2>&1');
}

/**
 * Claim a queued job under LOCK_EX; only the winner transitions to running.
 * Returns false if the job is no longer queued (cancelled/done/claimed elsewhere).
 */
function tn_job_claim(string $id): bool
{
    if (!tn_job_id_ok($id)) {
        return false;
    }
    $fp = @fopen(tn_job_state_path($id), 'c+');
    if (!$fp) {
        return false;
    }
    $won = false;
    try {
        if (!@flock($fp, LOCK_EX)) {
            return false;
        }
        $raw = stream_get_contents($fp);
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($state) || ($state['status'] ?? '') !== 'queued') {
            return false;
        }
        $state = array_merge($state, [
            'status' => 'running',
            'pid' => getmypid(),
            'started' => time(),
            'message' => '执行中',
            'updated' => time(),
        ]);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        fflush($fp);
        $won = true;
    } finally {
        @flock($fp, LOCK_UN);
        fclose($fp);
    }
    return $won;
}

/**
 * Wake queued heavy jobs (oldest first), spawning up to 2 workers. Spawned
 * workers self-select via slot flock, so over-spawning is harmless. Called on
 * job creation, worker finish, and by guard.sh as a safety net.
 */
function tn_job_dispatch(): void
{
    $queued = [];
    foreach (glob(TN_TMP . '/jobs/*.json') ?: [] as $f) {
        if (str_ends_with($f, '.spec.json')) {
            continue;
        }
        $j = tn_read_json_shared($f);
        if (!is_array($j) || ($j['status'] ?? '') !== 'queued' || !tn_job_heavy((string)($j['type'] ?? ''))) {
            continue;
        }
        $queued[] = $j;
    }
    usort($queued, fn($a, $b) => ((int)($a['created'] ?? 0)) <=> ((int)($b['created'] ?? 0)));
    $n = 0;
    foreach ($queued as $j) {
        if ($n >= 2) {
            break;
        }
        tn_job_spawn((string)$j['id']);
        $n++;
    }
}

function tn_job_new(string $type, string $title, array $spec, array $extraState = []): array
{
    $id = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
    $now = time();
    $state = array_merge([
        'id' => $id,
        'type' => $type,
        'title' => $title,
        'status' => 'queued',
        'progress' => 0,
        'total' => 0,
        'message' => '排队中',
        'created' => $now,
        'updated' => $now,
        'started' => null,
        'finished' => null,
        'pid' => null,
        'result' => null,
        'error' => null,
        'user' => tn_user() ?? 'root',
    ], $extraState);
    tn_write_json(tn_job_spec_path($id), ['type' => $type, 'params' => $spec, 'id' => $id]);
    tn_write_json(tn_job_state_path($id), $state);

    if (tn_job_heavy($type)) {
        tn_job_dispatch(); // respects the 2-slot cap; this job stays queued until claimed
    } else {
        tn_job_spawn($id);
    }
    tn_audit('job.start', ['type' => $type, 'id' => $id, 'spec' => $spec]);
    return $state;
}

function tn_job_list(int $limit = 30): array
{
    $files = glob(TN_TMP . '/jobs/*.json') ?: [];
    $jobs = [];
    foreach ($files as $f) {
        if (str_ends_with($f, '.spec.json')) {
            continue;
        }
        $j = tn_read_json_shared($f);
        if (is_array($j) && isset($j['id'])) {
            $jobs[] = $j;
        }
    }
    usort($jobs, fn($a, $b) => ((int)($b['updated'] ?? 0)) <=> ((int)($a['updated'] ?? 0)));
    return array_slice($jobs, 0, $limit);
}

function tn_job_cancel(string $id): array
{
    $st = tn_job_read($id);
    if (!$st) {
        tn_fail(404, 'no_job', '任务不存在');
    }
    if (in_array($st['status'] ?? '', ['done', 'error', 'cancelled'], true)) {
        return $st;
    }
    $pid = (int)($st['pid'] ?? 0);
    if ($pid > 0 && function_exists('posix_kill')) {
        @posix_kill($pid, 15);
    }
    tn_job_update($id, ['status' => 'cancelled', 'message' => '已取消']);
    tn_audit('job.cancel', ['id' => $id]);
    return tn_job_read($id) ?? $st;
}

function tn_job_purge(int $days = 2): void
{
    $cut = time() - $days * 86400;
    foreach (glob(TN_TMP . '/jobs/*.json') ?: [] as $f) {
        if ((int)@filemtime($f) >= $cut) {
            continue;
        }
        if (str_ends_with($f, '.spec.json')) {
            @unlink($f);
            @unlink(substr($f, 0, -strlen('.spec.json')) . '.json');
        } else {
            @unlink($f);
            @unlink(substr($f, 0, -strlen('.json')) . '.spec.json');
            @unlink(substr($f, 0, -strlen('.json')) . '.log');
        }
    }
}
