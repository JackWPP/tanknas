<?php
/** Storage: array, disks, SMART, shares, share sizes. */
declare(strict_types=1);

function tn_share_sizes(): array
{
    $data = tn_read_json(TN_TMP . '/share-sizes.json');
    if (!is_array($data)) {
        $data = tn_read_json(TN_FLASH . '/cache/share-sizes.json');
    }
    if (!is_array($data)) {
        return ['ts' => 0, 'sizes' => [], 'duration' => 0];
    }
    $data['sizes'] = is_array($data['sizes'] ?? null) ? $data['sizes'] : [];
    $data['ts'] = (int)($data['ts'] ?? 0);
    $data['duration'] = (int)($data['duration'] ?? 0);
    return $data;
}

function tn_shares(): array
{
    $ini = tn_ini(TN_STATE . '/shares.ini');
    $sec = tn_section_map(tn_ini(TN_STATE . '/sec.ini'));
    $nfs = tn_section_map(tn_ini(TN_STATE . '/sec_nfs.ini'));
    $sizes = tn_share_sizes();
    $out = [];
    foreach ($ini as $name => $s) {
        if (!is_array($s) || !isset($s['name'])) {
            continue;
        }
        $name = (string)$s['name'];
        $smb = is_array($sec[$name] ?? null) ? $sec[$name] : [];
        $nf = is_array($nfs[$name] ?? null) ? $nfs[$name] : [];
        $size = isset($sizes['sizes'][$name]) ? (int)$sizes['sizes'][$name] : null;
        $out[] = [
            'name' => $name,
            'comment' => (string)($s['comment'] ?? ''),
            'path' => '/mnt/user/' . $name,
            'exists' => is_dir('/mnt/user/' . $name),
            'allocator' => (string)($s['allocator'] ?? ''),
            'split_level' => (string)($s['splitLevel'] ?? ''),
            'floor' => (string)($s['floor'] ?? ''),
            'include' => (string)($s['include'] ?? ''),
            'exclude' => (string)($s['exclude'] ?? ''),
            'use_cache' => (string)($s['useCache'] ?? 'no'),
            'cache_pool' => (string)($s['cachePool'] ?? ''),
            'cow' => (string)($s['cow'] ?? 'auto'),
            'color' => (string)($s['color'] ?? ''),
            'exclusive' => (string)($s['exclusive'] ?? 'no'),
            'size' => $size,
            'size_ts' => (int)$sizes['ts'],
            'smb_export' => (string)($smb['export'] ?? '-'),
            'smb_security' => (string)($smb['security'] ?? 'public'),
            'smb_read_list' => (string)($smb['readList'] ?? ''),
            'smb_write_list' => (string)($smb['writeList'] ?? ''),
            'nfs_export' => (string)($nf['export'] ?? '-'),
            'nfs_security' => (string)($nf['security'] ?? 'public'),
            'nfs_host_list' => (string)($nf['hostList'] ?? ''),
        ];
    }
    usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $out;
}

function tn_storage(): array
{
    $array = tn_array_state();
    $disks = tn_disk_list();
    return [
        'array' => $array,
        'disks' => $disks,
        'shares' => tn_shares(),
        'share_sizes' => tn_share_sizes(),
        'var' => [
            'name' => (string)(tn_var()['NAME'] ?? 'tank'),
            'version' => (string)(tn_var()['version'] ?? ''),
            'timezone' => (string)(tn_var()['timeZone'] ?? ''),
            'security' => (string)(tn_var()['SECURITY'] ?? ''),
        ],
    ];
}

function tn_find_disk(string $nameOrDev): ?array
{
    foreach (tn_disk_list() as $d) {
        if ($d['name'] === $nameOrDev || $d['device'] === $nameOrDev) {
            return $d;
        }
    }
    return null;
}

function tn_smart(string $nameOrDev, bool $force = false): array
{
    $disk = tn_find_disk($nameOrDev);
    if ($disk === null || $disk['device'] === '') {
        tn_fail(404, 'no_disk', '磁盘不存在');
    }
    $dev = $disk['device'];
    if (!preg_match('/^(sd[a-z]+|nvme\d+n\d+|hd[a-z]+)$/', $dev)) {
        tn_fail(400, 'bad_device', '设备名非法');
    }
    $cachePath = TN_TMP . '/smart/' . $dev . '.json';
    if (!$force && is_file($cachePath) && (time() - (int)@filemtime($cachePath)) < 300) {
        $cached = tn_read_json($cachePath);
        if (is_array($cached)) {
            $cached['cached'] = true;
            return $cached;
        }
    }

    [$rc, $out] = tn_cmd(['smartctl', '-n', 'standby', '-a', '-j', '/dev/' . $dev], 25);
    $j = json_decode($out, true);
    if (!is_array($j)) {
        return [
            'ok' => false,
            'name' => $disk['name'],
            'device' => $dev,
            'error' => 'smartctl 返回无法解析的数据',
            'ts' => time(),
        ];
    }
    $messages = [];
    foreach (($j['smartctl']['messages'] ?? []) as $m) {
        if (is_array($m) && isset($m['string'])) {
            $messages[] = (string)$m['string'];
        }
    }
    $standby = false;
    foreach ($messages as $m) {
        if (stripos($m, 'STANDBY') !== false || stripos($m, 'sleep') !== false) {
            $standby = true;
        }
    }

    $attrs = [];
    foreach (($j['ata_smart_attributes']['table'] ?? []) as $a) {
        if (!is_array($a)) {
            continue;
        }
        $attrs[] = [
            'id' => (int)($a['id'] ?? 0),
            'name' => (string)($a['name'] ?? ''),
            'value' => (int)($a['value'] ?? 0),
            'worst' => (int)($a['worst'] ?? 0),
            'threshold' => (int)($a['thresh'] ?? 0),
            'raw' => (string)($a['raw']['string'] ?? ($a['raw']['value'] ?? '')),
            'failed' => (string)($a['when_failed'] ?? '') !== '',
        ];
    }
    $key = [];
    foreach ($attrs as $a) {
        if (in_array($a['id'], [5, 9, 187, 188, 194, 197, 198, 199], true)) {
            $key[] = $a;
        }
    }
    $nvme = null;
    if (isset($j['nvme_smart_health_information_log']) && is_array($j['nvme_smart_health_information_log'])) {
        $n = $j['nvme_smart_health_information_log'];
        $nvme = [
            'percentage_used' => $n['percentage_used'] ?? null,
            'media_errors' => $n['media_errors'] ?? null,
            'data_units_read' => $n['data_units_read'] ?? null,
            'data_units_written' => $n['data_units_written'] ?? null,
            'unsafe_shutdowns' => $n['unsafe_shutdowns'] ?? null,
            'power_cycles' => $n['power_cycles'] ?? null,
        ];
    }

    $result = [
        'ok' => true,
        'name' => $disk['name'],
        'device' => $dev,
        'ts' => time(),
        'cached' => false,
        'standby' => $standby,
        'messages' => $messages,
        'model' => (string)($j['model_name'] ?? $j['device']['model_name'] ?? ''),
        'serial' => (string)($j['serial_number'] ?? ''),
        'firmware' => (string)($j['firmware_version'] ?? ''),
        'capacity' => (int)($j['user_capacity']['bytes'] ?? 0),
        'rotation' => (int)($j['rotation_rate'] ?? 0),
        'passed' => isset($j['smart_status']['passed']) ? (bool)$j['smart_status']['passed'] : null,
        'temp' => isset($j['temperature']['current']) ? (int)$j['temperature']['current'] : null,
        'power_on_hours' => isset($j['power_on_time']['hours']) ? (int)$j['power_on_time']['hours'] : null,
        'power_cycles' => isset($j['power_cycle_count']) ? (int)$j['power_cycle_count'] : null,
        'messages_log' => count($messages),
        'attributes' => $attrs,
        'key_attributes' => $key,
        'nvme' => $nvme,
        'exit_status' => (int)($j['smartctl']['exit_status'] ?? $rc),
    ];

    tn_write_json($cachePath, $result);
    return $result;
}
