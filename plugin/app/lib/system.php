<?php
/** System + network info. */
declare(strict_types=1);

require_once __DIR__ . '/metrics.php'; // tn_cpu_info / tn_memory

function tn_unraid_version(): string
{
    $raw = @file_get_contents('/etc/unraid-version');
    if (is_string($raw) && preg_match('/version="([^"]+)"/', $raw, $m)) {
        return $m[1];
    }
    return 'unknown';
}

function tn_uptime(): int
{
    $raw = @file_get_contents('/proc/uptime');
    if (is_string($raw)) {
        return (int)floor((float)explode(' ', trim($raw))[0]);
    }
    return 0;
}

function tn_dmi_info(): array
{
    $cache = TN_TMP . '/cache/dmi.json';
    if (is_file($cache) && (time() - (int)@filemtime($cache)) < 3600) {
        $c = tn_read_json($cache);
        if (is_array($c)) {
            return $c;
        }
    }
    $out = ['board' => '', 'vendor' => '', 'system' => '', 'memory' => []];
    [$rc, $mem] = tn_cmd(['dmidecode', '-t', 'memory'], 15);
    if ($rc === 0) {
        $blocks = preg_split("/\n\s*\n/", $mem) ?: [];
        foreach ($blocks as $block) {
            if (!str_contains($block, 'Memory Device')) {
                continue;
            }
            if (!preg_match('/^\s*Size:\s*(.+)$/m', $block, $sz)) {
                continue;
            }
            $size = trim($sz[1]);
            if (str_contains($size, 'No Module Installed') || str_contains($size, 'Unknown')) {
                continue;
            }
            preg_match('/^\s*Locator:\s*(.+)$/m', $block, $loc);
            preg_match('/^\s*Speed:\s*(.+)$/m', $block, $spd);
            preg_match('/^\s*Manufacturer:\s*(.+)$/m', $block, $man);
            preg_match('/^\s*Type:\s*(.+)$/m', $block, $typ);
            $out['memory'][] = [
                'size' => $size,
                'locator' => trim($loc[1] ?? ''),
                'speed' => trim($spd[1] ?? ''),
                'manufacturer' => trim($man[1] ?? ''),
                'type' => trim($typ[1] ?? ''),
            ];
        }
    }
    $out['board'] = trim(tn_cmd_ok(['dmidecode', '-s', 'baseboard-product-name'], 8) ?? '');
    $out['vendor'] = trim(tn_cmd_ok(['dmidecode', '-s', 'baseboard-manufacturer'], 8) ?? '');
    $out['system'] = trim(tn_cmd_ok(['dmidecode', '-s', 'system-product-name'], 8) ?? '');
    tn_write_json($cache, $out);
    return $out;
}

function tn_network_info(): array
{
    $interfaces = [];
    [$rc, $out] = tn_cmd(['ip', '-4', '-o', 'addr', 'show'], 6);
    if ($rc === 0) {
        foreach (explode("\n", $out) as $line) {
            if (!preg_match('/^\d+:\s+(\S+)\s+inet\s+([0-9.]+)\/(\d+)\s+.*scope\s+(\S+)/', $line, $m)) {
                continue;
            }
            $name = $m[1];
            if ($name === 'lo') {
                continue;
            }
            $interfaces[$name]['name'] = $name;
            $interfaces[$name]['ip'] = $m[2];
            $interfaces[$name]['prefix'] = (int)$m[3];
            $interfaces[$name]['scope'] = $m[4];
        }
    }
    foreach ($interfaces as $name => &$if) {
        $if['mac'] = trim((string)@file_get_contents('/sys/class/net/' . $name . '/address'));
        $state = trim((string)@file_get_contents('/sys/class/net/' . $name . '/operstate'));
        $if['state'] = $state !== '' ? $state : 'unknown';
        $speed = @file_get_contents('/sys/class/net/' . $name . '/speed');
        $if['speed_mbps'] = is_numeric(trim((string)$speed)) ? (int)trim((string)$speed) : null;
        $if['virtual'] = in_array($name, ['lo', 'docker0', 'virbr0', 'vhost0'], true);
    }
    unset($if);

    $gateway = '';
    [$grc, $gout] = tn_cmd(['ip', 'route', 'show', 'default'], 6);
    if ($grc === 0 && preg_match('/default via ([0-9.]+)/', $gout, $m)) {
        $gateway = $m[1];
    }
    $dns = [];
    foreach (@file('/etc/resolv.conf') ?: [] as $line) {
        if (preg_match('/^\s*nameserver\s+(\S+)/', $line, $m)) {
            $dns[] = $m[1];
        }
    }
    $name = gethostname() ?: 'tank';
    $var = tn_var();
    return [
        'interfaces' => array_values($interfaces),
        'gateway' => $gateway,
        'dns' => $dns,
        'hostname' => $name,
        'mdns' => $name . '.local',
        'domain' => (string)($var['LOCAL_TLD'] ?? 'local'),
        'ports' => [
            'http' => (int)($var['PORT'] ?? 80),
            'https' => (int)($var['PORTSSL'] ?? 443),
            'ssl' => (string)($var['USE_SSL'] ?? 'no') === 'yes',
            'ssh' => (string)($var['USE_SSH'] ?? 'no') === 'yes' ? (int)($var['PORTSSH'] ?? 22) : 0,
        ],
    ];
}

function tn_system_info(): array
{
    $mem = tn_memory();
    $cpu = tn_cpu_info();
    $dmi = tn_dmi_info();
    $version = tn_unraid_version();
    $dockerVersion = tn_cmd_ok(['docker', 'version', '--format', '{{.Server.Version}}'], 6);
    $phpVersion = PHP_VERSION;
    [$nrc, $nginx] = tn_cmd(['nginx', '-v'], 5);
    $nginxVersion = '';
    if (preg_match('#nginx/([0-9.]+)#', $nginx, $m)) {
        $nginxVersion = $m[1];
    }
    $tsVersion = '';
    if (is_file('/usr/local/sbin/tailscale')) {
        [$trc, $tver] = tn_cmd(['/usr/local/sbin/tailscale', 'version'], 8);
        if ($trc === 0 && preg_match('/^([0-9.]+)/m', $tver, $m)) {
            $tsVersion = $m[1];
        }
    }
    $flash = @disk_total_space('/boot') ?: 0;
    $flashFree = @disk_free_space('/boot') ?: 0;
    $sysModel = (string)(tn_var()['SYS_MODEL'] ?? '');
    $boardName = (string)($dmi['board'] ?? '');
    $boardVendor = (string)($dmi['vendor'] ?? '');
    if ($boardName === '' || preg_match('/default string|to be filled|unknown/i', $boardName)) {
        $boardName = $sysModel !== '' ? $sysModel : '—';
    }
    if (preg_match('/default string|to be filled|unknown/i', $boardVendor)) {
        $boardVendor = '';
    }
    return [
        'unraid_version' => $version,
        'hostname' => gethostname() ?: '',
        'kernel' => php_uname('r'),
        'arch' => php_uname('m'),
        'uptime' => tn_uptime(),
        'boot_time' => time() - tn_uptime(),
        'timezone' => date_default_timezone_get(),
        'time' => date('c'),
        'cpu' => $cpu,
        'memory' => $mem,
        'board' => ['name' => $boardName, 'vendor' => $boardVendor, 'system' => $dmi['system']],
        'memory_modules' => $dmi['memory'],
        'versions' => [
            'php' => $phpVersion,
            'nginx' => $nginxVersion,
            'docker' => trim((string)$dockerVersion),
            'tailscale' => $tsVersion,
            'tanknas' => TN_VERSION,
        ],
        'flash' => ['total' => $flash, 'free' => $flashFree],
    ];
}

function tn_tasks(): array
{
    $cron = tn_cmd_ok(['crontab', '-l'], 6) ?? '';
    $rows = [];
    foreach (explode("\n", $cron) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (preg_match('/^(\S+\s+\S+\s+\S+\s+\S+\s+\S+)\s+(.+)$/', $line, $m)) {
            $rows[] = ['schedule' => $m[1], 'command' => $m[2], 'source' => 'cron'];
        }
    }
    $scripts = [];
    foreach (glob('/boot/config/plugins/user.scripts/scripts/*/script') ?: [] as $f) {
        $scripts[] = [
            'name' => basename(dirname($f)),
            'description' => trim((string)@file_get_contents(dirname($f) . '/description')),
            'schedule' => trim((string)@file_get_contents(dirname($f) . '/schedule')),
        ];
    }
    return ['cron' => $rows, 'user_scripts' => $scripts];
}
