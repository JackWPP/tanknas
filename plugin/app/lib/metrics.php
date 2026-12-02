<?php
/** Live metrics: CPU / memory / network / disk IO / temperatures. */
declare(strict_types=1);

function tn_cpu_counters(): array
{
    $out = [];
    $fh = @fopen('/proc/stat', 'r');
    if (!$fh) {
        return $out;
    }
    while (($line = fgets($fh)) !== false) {
        if (!preg_match('/^cpu(\d*)\s+(.+)$/', trim($line), $m)) {
            continue;
        }
        $v = array_map('intval', preg_split('/\s+/', trim($m[2])));
        $idle = ($v[3] ?? 0) + ($v[4] ?? 0);
        $total = array_sum($v);
        $key = $m[1] === '' ? 'all' : 'cpu' . $m[1];
        $out[$key] = ['total' => $total, 'idle' => $idle];
    }
    fclose($fh);
    return $out;
}

function tn_net_counters(): array
{
    $out = [];
    $fh = @fopen('/proc/net/dev', 'r');
    if (!$fh) {
        return $out;
    }
    while (($line = fgets($fh)) !== false) {
        if (!str_contains($line, ':')) {
            continue;
        }
        [$name, $rest] = explode(':', $line, 2);
        $name = trim($name);
        if ($name === '' || $name === 'lo') {
            continue;
        }
        $v = preg_split('/\s+/', trim($rest));
        $out[$name] = ['rx' => (int)($v[0] ?? 0), 'tx' => (int)($v[8] ?? 0)];
    }
    fclose($fh);
    return $out;
}

function tn_disk_counters(): array
{
    $wanted = [];
    foreach (tn_disk_list() as $d) {
        if ($d['device'] !== '') {
            $wanted[$d['device']] = $d['name'];
        }
    }
    $out = [];
    $fh = @fopen('/proc/diskstats', 'r');
    if (!$fh) {
        return $out;
    }
    while (($line = fgets($fh)) !== false) {
        $v = preg_split('/\s+/', trim($line));
        if (count($v) < 14) {
            continue;
        }
        $name = $v[2];
        if (!preg_match('/^(sd[a-z]+|nvme\d+n\d+|md\d+)$/', $name)) {
            continue;
        }
        if ($wanted && !isset($wanted[$name])) {
            continue;
        }
        $out[$name] = [
            'label' => $wanted[$name] ?? $name,
            'r' => (int)$v[5] * 512,
            'w' => (int)$v[9] * 512,
        ];
    }
    fclose($fh);
    return $out;
}

function tn_memory(): array
{
    $m = [];
    foreach (@file('/proc/meminfo') ?: [] as $line) {
        if (preg_match('/^(\w+):\s+(\d+)\s+kB/', $line, $x)) {
            $m[$x[1]] = (int)$x[2] * 1024;
        }
    }
    $total = $m['MemTotal'] ?? 0;
    $available = $m['MemAvailable'] ?? max(0, $total - ($m['MemFree'] ?? 0));
    $used = max(0, $total - $available);
    $cache = ($m['Cached'] ?? 0) + ($m['SReclaimable'] ?? 0) - ($m['Shmem'] ?? 0);
    return [
        'total' => $total,
        'used' => $used,
        'available' => $available,
        'free' => $m['MemFree'] ?? 0,
        'buffers' => $m['Buffers'] ?? 0,
        'cached' => max(0, $cache),
        'swap_total' => $m['SwapTotal'] ?? 0,
        'swap_free' => $m['SwapFree'] ?? 0,
        'used_pct' => $total > 0 ? round(($used / $total) * 100, 1) : 0,
    ];
}

function tn_cpu_info(): array
{
    $model = 'Unknown CPU';
    $mhz = null;
    foreach (@file('/proc/cpuinfo') ?: [] as $line) {
        if ($model === 'Unknown CPU' && preg_match('/^model name\s*:\s*(.+)$/', $line, $m)) {
            $model = trim($m[1]);
        }
        if ($mhz === null && preg_match('/^cpu MHz\s*:\s*([0-9.]+)/', $line, $m)) {
            $mhz = (float)$m[1];
        }
    }
    $freqs = [];
    foreach (glob('/sys/devices/system/cpu/cpu*/cpufreq/scaling_cur_freq') ?: [] as $f) {
        $v = @file_get_contents($f);
        if ($v !== false && is_numeric(trim($v))) {
            $freqs[] = ((int)trim($v)) / 1000;
        }
    }
    if ($freqs) {
        $mhz = array_sum($freqs) / count($freqs);
    }
    $cores = 0;
    foreach (@file('/proc/cpuinfo') ?: [] as $line) {
        if (str_starts_with($line, 'processor')) {
            $cores++;
        }
    }
    return [
        'model' => $model,
        'cores' => max(1, $cores),
        'freq_mhz' => $mhz !== null ? (int)round($mhz) : null,
    ];
}

function tn_sensors(bool $force = false): array
{
    $cache = TN_TMP . '/sensors.json';
    if (!$force && is_file($cache) && (time() - (int)@filemtime($cache)) < 5) {
        $c = tn_read_json($cache);
        if (is_array($c)) {
            return $c;
        }
    }
    [$rc, $out] = tn_cmd(['sensors', '-j'], 6);
    $cpu = null;
    $board = null;
    $all = [];
    if ($rc === 0 && $out !== '') {
        $j = json_decode($out, true);
        if (is_array($j)) {
            foreach ($j as $chip => $data) {
                if (!is_array($data)) {
                    continue;
                }
                foreach ($data as $label => $props) {
                    if (!is_array($props)) {
                        continue;
                    }
                    foreach ($props as $k => $v) {
                        if (preg_match('/^temp\d+_input$/', (string)$k) && is_numeric($v)) {
                            $t = round((float)$v, 1);
                            $all[] = ['chip' => $chip, 'label' => $label, 'value' => $t];
                            if ($cpu === null && str_contains($chip, 'coretemp') && stripos($label, 'package') !== false) {
                                $cpu = $t;
                            }
                            if ($board === null && str_contains($chip, 'acpitz')) {
                                $board = $t;
                            }
                            if ($cpu === null && str_contains($chip, 'coretemp')) {
                                $cpu = $t;
                            }
                        }
                    }
                }
            }
        }
    }
    $res = ['cpu' => $cpu, 'board' => $board, 'all' => $all, 'ts' => time()];
    tn_write_json($cache, $res);
    return $res;
}

function tn_metrics(bool $withSensors = true): array
{
    if (!is_dir(TN_TMP)) {
        @mkdir(TN_TMP, 0777, true);
    }
    $now = microtime(true);
    $cpu = tn_cpu_counters();
    $net = tn_net_counters();
    $io = tn_disk_counters();

    $statePath = TN_TMP . '/metrics-state.json';
    $prev = null;
    $fp = @fopen($statePath, 'c+');
    if ($fp) {
        @flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $prev = $decoded;
            }
        }
    }

    // First call after boot has no previous counters: take a short sample so the
    // dashboard does not open with a meaningless 0% CPU reading.
    if (!is_array($prev)) {
        $snap = ['ts' => microtime(true), 'cpu' => $cpu, 'net' => $net, 'io' => $io];
        usleep(120000);
        $cpu = tn_cpu_counters();
        $net = tn_net_counters();
        $io = tn_disk_counters();
        $prev = $snap;
        $now = microtime(true);
    }

    $dt = 0.0;
    if (is_array($prev) && isset($prev['ts'])) {
        $dt = $now - (float)$prev['ts'];
        if ($dt < 0.15 || $dt > 120) {
            $dt = 0.0;
        }
    }

    $usage = ['all' => 0.0];
    foreach ($cpu as $key => $cur) {
        $pct = 0.0;
        if ($dt > 0 && isset($prev['cpu'][$key])) {
            $p = $prev['cpu'][$key];
            $dtTotal = $cur['total'] - (int)$p['total'];
            $dtIdle = $cur['idle'] - (int)$p['idle'];
            if ($dtTotal > 0) {
                $pct = max(0, min(100, (1 - ($dtIdle / $dtTotal)) * 100));
            }
        }
        $usage[$key] = round($pct, 1);
    }

    $interfaces = [];
    foreach ($net as $name => $cur) {
        $rxRate = 0;
        $txRate = 0;
        if ($dt > 0 && isset($prev['net'][$name])) {
            $p = $prev['net'][$name];
            $rxRate = max(0, (int)round(($cur['rx'] - (int)$p['rx']) / $dt));
            $txRate = max(0, (int)round(($cur['tx'] - (int)$p['tx']) / $dt));
        }
        $interfaces[] = [
            'name' => $name,
            'rx' => $cur['rx'],
            'tx' => $cur['tx'],
            'rx_rate' => $rxRate,
            'tx_rate' => $txRate,
        ];
    }

    $ioOut = [];
    $dr = 0;
    $dw = 0;
    foreach ($io as $name => $cur) {
        $rRate = 0;
        $wRate = 0;
        if ($dt > 0 && isset($prev['io'][$name])) {
            $p = $prev['io'][$name];
            $rRate = max(0, (int)round(($cur['r'] - (int)$p['r']) / $dt));
            $wRate = max(0, (int)round(($cur['w'] - (int)$p['w']) / $dt));
        }
        $dr += $rRate;
        $dw += $wRate;
        $ioOut[] = ['dev' => $name, 'label' => $cur['label'], 'read_rate' => $rRate, 'write_rate' => $wRate];
    }

    if ($fp) {
        $newState = [
            'ts' => $now,
            'cpu' => $cpu,
            'net' => $net,
            'io' => array_map(fn($x) => ['r' => $x['r'], 'w' => $x['w']], $io),
        ];
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($newState));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    $load = [0.0, 0.0, 0.0];
    $la = @file_get_contents('/proc/loadavg');
    if (is_string($la)) {
        $parts = preg_split('/\s+/', trim($la));
        $load = [(float)($parts[0] ?? 0), (float)($parts[1] ?? 0), (float)($parts[2] ?? 0)];
    }
    $uptime = 0;
    $up = @file_get_contents('/proc/uptime');
    if (is_string($up)) {
        $uptime = (int)floor((float)explode(' ', trim($up))[0]);
    }

    $sensors = $withSensors ? tn_sensors() : ['cpu' => null, 'board' => null, 'all' => []];
    $disks = tn_disk_list();
    $diskTemps = [];
    foreach ($disks as $d) {
        if ($d['temp'] !== null) {
            $diskTemps[$d['name']] = $d['temp'];
        }
    }

    $mem = tn_memory();
    $cpuInfo = tn_cpu_info();

    return [
        'ts' => time(),
        'uptime' => $uptime,
        'load' => $load,
        'cpu' => [
            'usage' => $usage['all'] ?? 0,
            'cores' => array_values(array_filter($usage, fn($k) => $k !== 'all', ARRAY_FILTER_USE_KEY)),
            'per_core' => array_values(array_diff_key($usage, ['all' => 0])),
            'model' => $cpuInfo['model'],
            'core_count' => $cpuInfo['cores'],
            'freq_mhz' => $cpuInfo['freq_mhz'],
            'temp' => $sensors['cpu'],
        ],
        'memory' => $mem,
        'network' => [
            'interfaces' => $interfaces,
            'rx_rate' => array_sum(array_column($interfaces, 'rx_rate')),
            'tx_rate' => array_sum(array_column($interfaces, 'tx_rate')),
        ],
        'io' => [
            'devices' => $ioOut,
            'read_rate' => $dr,
            'write_rate' => $dw,
        ],
        'temps' => [
            'cpu' => $sensors['cpu'],
            'board' => $sensors['board'],
            'disks' => $diskTemps,
        ],
    ];
}
