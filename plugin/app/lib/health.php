<?php
/** "Health advisor" checks for the dashboard. */
declare(strict_types=1);

function tn_health(array $storage, ?array $metrics = null, ?array $ts = null, ?array $notif = null): array
{
    $issues = [];
    $array = $storage['array'] ?? [];
    $disks = $storage['disks'] ?? [];
    $shares = $storage['shares'] ?? [];
    $sizes = $storage['share_sizes'] ?? ['ts' => 0];

    if (empty($array['started'])) {
        $issues[] = ['id' => 'array_stopped', 'level' => 'critical', 'title' => '阵列未启动', 'detail' => '存储、共享和 Docker 在阵列启动前不可用。'];
    }
    if (!empty($array['started']) && empty($array['has_parity'])) {
        $issues[] = ['id' => 'no_parity', 'level' => 'warning', 'title' => '没有校验盘', 'detail' => '单盘或数据盘无校验，磁盘故障时无法重建数据。'];
    }
    $pct = (float)($array['used_pct'] ?? 0);
    if ($pct >= 90) {
        $issues[] = ['id' => 'array_full', 'level' => 'critical', 'title' => '阵列空间不足', 'detail' => "已使用 {$pct}%，写入可能失败。"];
    } elseif ($pct >= 85) {
        $issues[] = ['id' => 'array_high', 'level' => 'warning', 'title' => '阵列空间偏高', 'detail' => "已使用 {$pct}%，建议清理或扩容。"];
    }
    $cpct = (float)($array['cache_used_pct'] ?? 0);
    if ($cpct >= 90) {
        $issues[] = ['id' => 'cache_full', 'level' => 'warning', 'title' => '缓存池空间不足', 'detail' => "缓存池已使用 {$cpct}%。"];
    }

    foreach ($disks as $d) {
        $name = $d['name'];
        $temp = $d['temp'];
        if ($d['status'] !== 'DISK_OK' && $d['status'] !== '') {
            $issues[] = ['id' => 'disk_status_' . $name, 'level' => 'critical', 'title' => "{$name} 状态异常", 'detail' => $d['status']];
        }
        if ($d['fs_status'] !== '' && $d['fs_type'] !== '' && $d['fs_status'] !== 'Mounted') {
            $issues[] = ['id' => 'disk_fs_' . $name, 'level' => 'critical', 'title' => "{$name} 未挂载", 'detail' => $d['fs_status']];
        }
        if ($temp !== null && $temp >= 55) {
            $issues[] = ['id' => 'disk_temp_' . $name, 'level' => 'critical', 'title' => "{$name} 温度过高", 'detail' => "{$temp}°C，请检查散热。"];
        } elseif ($temp !== null && $temp >= 45) {
            $issues[] = ['id' => 'disk_temp_' . $name, 'level' => 'warning', 'title' => "{$name} 温度偏高", 'detail' => "{$temp}°C。"];
        }
        if ($d['used_pct'] >= 95) {
            $issues[] = ['id' => 'disk_full_' . $name, 'level' => 'warning', 'title' => "{$name} 空间将满", 'detail' => "已使用 {$d['used_pct']}%。"];
        }
        if ($d['num_errors'] > 0) {
            $issues[] = ['id' => 'disk_err_' . $name, 'level' => 'warning', 'title' => "{$name} 读写错误", 'detail' => "累计 {$d['num_errors']} 次。"];
        }
    }

    foreach (glob(TN_TMP . '/smart/*.json') ?: [] as $f) {
        $j = tn_read_json($f);
        if (!is_array($j) || empty($j['ok'])) {
            continue;
        }
        $name = (string)($j['name'] ?? basename($f, '.json'));
        if (array_key_exists('passed', $j) && $j['passed'] === false) {
            $issues[] = ['id' => 'smart_fail_' . $name, 'level' => 'critical', 'title' => "{$name} SMART 检测失败", 'detail' => '磁盘可能即将故障，请尽快备份。'];
        }
        foreach (($j['attributes'] ?? []) as $a) {
            if (!is_array($a)) {
                continue;
            }
            $raw = preg_replace('/\D/', '', (string)($a['raw'] ?? ''));
            $rawNum = $raw !== '' ? (int)$raw : 0;
            if ((int)($a['id'] ?? 0) === 5 && $rawNum > 0) {
                $issues[] = ['id' => 'smart_realloc_' . $name, 'level' => 'warning', 'title' => "{$name} 有重映射扇区", 'detail' => "计数 {$rawNum}。"];
            }
            if ((int)($a['id'] ?? 0) === 197 && $rawNum > 0) {
                $issues[] = ['id' => 'smart_pending_' . $name, 'level' => 'critical', 'title' => "{$name} 存在待映射扇区", 'detail' => "计数 {$rawNum}，建议立刻备份。"];
            }
        }
    }

    $dns = [];
    foreach (@file('/etc/resolv.conf') ?: [] as $line) {
        if (preg_match('/^\s*nameserver\s+(\S+)/', $line, $m)) {
            $dns[] = $m[1];
        }
    }
    if (!$dns) {
        $issues[] = ['id' => 'dns', 'level' => 'warning', 'title' => 'DNS 未配置', 'detail' => 'NAS 无法解析域名，影响 Tailscale 与容器。'];
    }

    if (is_array($ts)) {
        if (!empty($ts['enabled']) && ($ts['backend'] ?? '') !== 'Running') {
            $issues[] = ['id' => 'tailscale', 'level' => 'warning', 'title' => 'Tailscale 未连接', 'detail' => '远程访问当前不可用，可在“系统 → 远程访问”中登录。'];
        }
    }

    if (is_array($notif) && (int)($notif['alert_count'] ?? 0) > 0) {
        $issues[] = ['id' => 'notifications', 'level' => 'warning', 'title' => '存在未读告警', 'detail' => $notif['alert_count'] . ' 条告警通知待处理。'];
    }

    $age = $sizes['ts'] > 0 ? time() - (int)$sizes['ts'] : null;
    if ($age === null) {
        $issues[] = ['id' => 'share_sizes_missing', 'level' => 'info', 'title' => '共享容量尚未统计', 'detail' => '可在存储页手动刷新，或等待每日 03:30 自动统计。'];
    } elseif ($age > 72 * 3600) {
        $issues[] = ['id' => 'share_sizes_stale', 'level' => 'info', 'title' => '共享容量数据较旧', 'detail' => '上次统计于 ' . date('m-d H:i', (int)$sizes['ts']) . '。'];
    }

    // 云备份状态（/var/log 是 tmpfs，重启后首次 04:20 运行前无文件，静默跳过）
    $cb = tn_read_json(TN_LOG . '/cloud-backup.status.json');
    if (is_array($cb) && (int)($cb['enabled'] ?? 0) === 1) {
        $cbTs = strtotime((string)($cb['ts'] ?? '')) ?: 0;
        $cbAge = $cbTs > 0 ? time() - $cbTs : null;
        if (empty($cb['ok']) && $cbAge !== null && $cbAge <= 26 * 3600) {
            $issues[] = ['id' => 'cloud_backup_fail', 'level' => 'warning', 'title' => '云备份失败', 'detail' => trim((string)($cb['message'] ?? '')) . '（' . date('m-d H:i', $cbTs) . '，详见 /var/log/tanknas/cloud-backup.log）'];
        } elseif ($cbAge === null || $cbAge > 26 * 3600) {
            $issues[] = ['id' => 'cloud_backup_stale', 'level' => 'info', 'title' => '云备份状态过期', 'detail' => $cbTs > 0 ? '上次运行 ' . date('m-d H:i', $cbTs) . '，超过 26 小时未更新。' : '尚无备份运行记录。'];
        }
    }

    $score = 100;
    $counts = ['critical' => 0, 'warning' => 0, 'info' => 0];
    foreach ($issues as $i) {
        $counts[$i['level']] = ($counts[$i['level']] ?? 0) + 1;
        $score -= $i['level'] === 'critical' ? 25 : ($i['level'] === 'warning' ? 8 : 2);
    }
    $score = max(5, min(100, $score));
    $level = $score >= 90 ? 'good' : ($score >= 70 ? 'warning' : 'critical');

    return [
        'score' => $score,
        'level' => $level,
        'issues' => $issues,
        'counts' => $counts,
        'checked_at' => time(),
        'share_count' => count($shares),
    ];
}
