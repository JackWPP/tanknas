<?php
/** Docker (Unraid dockerMan) read + start/stop controls. */
declare(strict_types=1);

function tn_docker_available(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    [$rc] = tn_cmd(['docker', 'version', '--format', '{{.Server.Version}}'], 5);
    $ok = $rc === 0;
    return $ok;
}

function tn_docker_validate_id(string $id): string
{
    $id = trim($id);
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/', $id)) {
        tn_fail(400, 'bad_container', '容器 ID/名称非法');
    }
    return $id;
}

function tn_docker_stats(bool $force = false): array
{
    $cache = TN_TMP . '/cache/docker-stats.json';
    if (!$force && is_file($cache) && (time() - (int)@filemtime($cache)) < 4) {
        $c = tn_read_json($cache);
        if (is_array($c)) {
            return $c;
        }
    }
    [$rc, $out] = tn_cmd(['docker', 'stats', '--no-stream', '--format', '{{json .}}'], 25);
    $map = [];
    if ($rc === 0) {
        foreach (explode("\n", $out) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }
            $j = json_decode($line, true);
            if (!is_array($j)) {
                continue;
            }
            $map[(string)($j['ID'] ?? $j['Name'] ?? '')] = [
                'cpu' => (string)($j['CPUPerc'] ?? ''),
                'mem' => (string)($j['MemUsage'] ?? ''),
                'mem_pct' => (string)($j['MemPerc'] ?? ''),
                'net' => (string)($j['NetIO'] ?? ''),
                'block' => (string)($j['BlockIO'] ?? ''),
                'pids' => (string)($j['PIDs'] ?? ''),
                'name' => (string)($j['Name'] ?? ''),
            ];
        }
    }
    tn_write_json($cache, $map);
    return $map;
}

function tn_docker_inspect_map(array $ids): array
{
    if (!$ids) {
        return [];
    }
    $argv = array_merge(['docker', 'inspect'], $ids);
    [$rc, $out] = tn_cmd($argv, 30);
    if ($rc !== 0) {
        return [];
    }
    $j = json_decode($out, true);
    if (!is_array($j)) {
        return [];
    }
    $map = [];
    foreach ($j as $c) {
        if (!is_array($c)) {
            continue;
        }
        $name = ltrim((string)($c['Name'] ?? ''), '/');
        $map[$name] = $c;
        $map[(string)($c['Id'] ?? '')] = $c;
        $map[substr((string)($c['Id'] ?? ''), 0, 12)] = $c;
    }
    return $map;
}

function tn_docker_list(bool $withStats = false): array
{
    if (!tn_docker_available()) {
        return ['available' => false, 'containers' => [], 'images' => [], 'error' => 'Docker 服务未运行'];
    }
    [$rc, $out] = tn_cmd(['docker', 'ps', '-aq'], 12);
    $ids = [];
    if ($rc === 0) {
        foreach (explode("\n", trim($out)) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $ids[] = $line;
            }
        }
    }
    $inspect = tn_docker_inspect_map($ids);
    $stats = $withStats ? tn_docker_stats() : [];

    $containers = [];
    foreach ($ids as $id) {
        $c = $inspect[$id] ?? $inspect[substr($id, 0, 12)] ?? null;
        if (!is_array($c)) {
            continue;
        }
        $fullId = (string)($c['Id'] ?? $id);
        $name = ltrim((string)($c['Name'] ?? ''), '/');
        $config = is_array($c['Config'] ?? null) ? $c['Config'] : [];
        $st = is_array($c['State'] ?? null) ? $c['State'] : [];
        $state = strtolower((string)($st['Status'] ?? 'unknown'));
        $exit = isset($st['ExitCode']) ? (int)$st['ExitCode'] : null;
        $mounts = [];
        foreach (($c['Mounts'] ?? []) as $m) {
            if (is_array($m)) {
                $mounts[] = [
                    'type' => (string)($m['Type'] ?? ''),
                    'source' => (string)($m['Source'] ?? ''),
                    'dest' => (string)($m['Destination'] ?? ''),
                    'rw' => (bool)($m['RW'] ?? true),
                ];
            }
        }
        $ports = [];
        $portsText = [];
        foreach (($c['NetworkSettings']['Ports'] ?? []) as $containerPort => $bindings) {
            if (is_array($bindings) && $bindings) {
                foreach ($bindings as $b) {
                    $hp = (string)($b['HostIp'] ?? '');
                    $pp = (string)($b['HostPort'] ?? '');
                    $ports[] = ['container' => (string)$containerPort, 'host_ip' => $hp, 'host_port' => $pp];
                    $portsText[] = ($hp !== '' && $hp !== '0.0.0.0' ? $hp . ':' : '') . $pp . ' → ' . $containerPort;
                }
            } else {
                $ports[] = ['container' => (string)$containerPort, 'host_ip' => '', 'host_port' => ''];
            }
        }
        $networks = array_keys((array)($c['NetworkSettings']['Networks'] ?? []));
        $env = [];
        foreach (($config['Env'] ?? []) as $e) {
            if (is_string($e)) {
                [$k, $v] = array_pad(explode('=', $e, 2), 2, '');
                $env[] = ['key' => $k, 'value' => $v];
            }
        }
        $statusText = $state === 'running' ? '运行中' : ($state === 'paused' ? '已暂停' : ($state === 'exited' ? '已退出' . ($exit !== null ? ' (' . $exit . ')' : '') : $state));
        $stat = $stats[$id] ?? $stats[$fullId] ?? $stats[$name] ?? null;
        $containers[] = [
            'id' => $fullId,
            'short_id' => substr($fullId, 0, 12),
            'name' => $name,
            'image' => (string)($config['Image'] ?? ''),
            'state' => $state,
            'status' => $statusText,
            'running' => $state === 'running',
            'paused' => $state === 'paused',
            'ports_text' => implode(', ', $portsText),
            'ports' => $ports,
            'networks' => $networks,
            'mounts' => $mounts,
            'created_at' => (string)($c['Created'] ?? ''),
            'running_for' => (string)($st['StartedAt'] ?? ''),
            'command' => implode(' ', array_map('strval', (array)($config['Cmd'] ?? []))),
            'size' => '',
            'restart_policy' => (string)($c['HostConfig']['RestartPolicy']['Name'] ?? ''),
            'started_at' => (string)($st['StartedAt'] ?? ''),
            'finished_at' => (string)($st['FinishedAt'] ?? ''),
            'exit_code' => $exit,
            'health' => (string)($st['Health']['Status'] ?? ''),
            'env' => $env,
            'labels' => (array)($config['Labels'] ?? []),
            'stats' => $stat,
        ];
    }
    usort($containers, function ($a, $b) {
        if ($a['running'] !== $b['running']) {
            return $a['running'] ? -1 : 1;
        }
        return strcasecmp($a['name'], $b['name']);
    });

    $images = [];
    [$irc, $iout] = tn_cmd(['docker', 'images', '--format', '{{json .}}'], 15);
    if ($irc === 0) {
        foreach (explode("\n", $iout) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }
            $j = json_decode($line, true);
            if (is_array($j)) {
                $images[] = [
                    'repository' => (string)($j['Repository'] ?? ''),
                    'tag' => (string)($j['Tag'] ?? ''),
                    'id' => (string)($j['ID'] ?? ''),
                    'size' => (string)($j['Size'] ?? ''),
                    'created' => (string)($j['CreatedSince'] ?? ''),
                    'dangling' => (string)($j['Repository'] ?? '') === '<none>',
                ];
            }
        }
    }

    return [
        'available' => true,
        'containers' => $containers,
        'images' => $images,
        'running' => count(array_filter($containers, fn($c) => $c['running'])),
        'total' => count($containers),
    ];
}

function tn_docker_logs(string $id, int $lines = 200): array
{
    $id = tn_docker_validate_id($id);
    $lines = max(10, min(2000, $lines));
    [$rc, $out] = tn_cmd(['docker', 'logs', '--tail', (string)$lines, '--timestamps', $id], 20);
    $out = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $out) ?? $out;
    return ['id' => $id, 'lines' => explode("\n", $out), 'ok' => $rc === 0 || $out !== ''];
}

function tn_docker_action(string $op, string $id): array
{
    $id = tn_docker_validate_id($id);
    $ops = ['start', 'stop', 'restart', 'pause', 'unpause'];
    if (!in_array($op, $ops, true)) {
        tn_fail(400, 'bad_op', '不支持的操作');
    }
    [$rc, $out] = tn_cmd(['docker', $op, $id], 90);
    tn_audit('docker.' . $op, ['container' => $id], $rc === 0, $out);
    return ['ok' => $rc === 0, 'output' => $out];
}

function tn_docker_inspect(string $id): array
{
    $id = tn_docker_validate_id($id);
    [$rc, $out] = tn_cmd(['docker', 'inspect', $id], 20);
    if ($rc !== 0) {
        tn_fail(404, 'not_found', '容器不存在');
    }
    $j = json_decode($out, true);
    if (!is_array($j) || !isset($j[0])) {
        tn_fail(500, 'inspect_failed', '无法读取容器详情');
    }
    return $j[0];
}
