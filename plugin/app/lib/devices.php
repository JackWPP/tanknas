<?php
/**
 * LAN devices: registry, Wake-on-LAN, live status and VNC gateway metadata.
 *
 * The registry lives on flash (devices.json) so it survives reboots and plugin
 * upgrades. Runtime status is kept in tmpfs and refreshed by devices-watch.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/system.php';

const TN_DEVICES_FILE = TN_FLASH . '/devices.json';
const TN_DEVICES_DIR = TN_TMP . '/devices';
const TN_DEVICES_STATE = TN_DEVICES_DIR . '/state.json';
const TN_DEVICES_LOG = TN_LOG . '/devices.log';
const TN_DEVICE_TYPES = ['pc', 'nas', 'tv', 'phone', 'router', 'other'];
const TN_POWER_TYPES = ['none', 'tasmota', 'shelly1', 'shelly2', 'esphome', 'generic'];

function tn_devices_log(string $msg): void
{
    @mkdir(TN_LOG, 0777, true);
    $file = TN_DEVICES_LOG;
    if (is_file($file) && filesize($file) > 2 * 1024 * 1024) {
        @rename($file, $file . '.1');
    }
    @file_put_contents($file, date('c') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function tn_bool($v): bool
{
    if (is_bool($v)) {
        return $v;
    }
    if (is_int($v) || is_float($v)) {
        return $v !== 0;
    }
    return in_array(strtolower(trim((string)$v)), ['1', 'true', 'yes', 'on', 'enabled'], true);
}

function tn_device_mac_norm(string $mac): string
{
    $hex = strtolower((string)preg_replace('/[^0-9a-f]/i', '', $mac));
    if (strlen($hex) !== 12) {
        return '';
    }
    return strtoupper(implode(':', str_split($hex, 2)));
}

function tn_power_defaults(): array
{
    return [
        'type' => 'none',
        'scheme' => 'http',
        'host' => '',
        'port' => 80,
        'channel' => 0,
        'entity' => '',
        'user' => '',
        'pass' => '',
        'token' => '',
        'on_url' => '',
        'off_url' => '',
        'status_url' => '',
        'method' => 'GET',
        'off_delay' => 6,
        'wol_after' => true,
        'auto_cycle' => false,
        'cycle_after' => 900,
        'max_cycles' => 1,
        'tls_insecure' => false,
    ];
}

/** Normalize the nested power-controller settings of a device. */
function tn_power_normalize(array $in, array $base, bool $strict = false): array
{
    $d = array_replace(tn_power_defaults(), $base, $in);
    $type = strtolower(trim((string)($d['type'] ?? 'none')));
    if (!in_array($type, TN_POWER_TYPES, true)) {
        $type = 'none';
    }
    $scheme = strtolower(trim((string)($d['scheme'] ?? 'http')));
    if (!in_array($scheme, ['http', 'https'], true)) {
        $scheme = 'http';
    }
    $host = trim((string)($d['host'] ?? ''));
    if ($host !== '' && preg_match('#^https?://#i', $host)) {
        $scheme = strtolower((string)substr($host, 0, strpos($host, ':')));
        $host = (string)preg_replace('#^https?://#i', '', $host);
    }
    if ($host !== '' && !preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?(?::\d{1,5})?(?:\/.*)?$/', $host)
        && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        if ($strict) {
            throw new RuntimeException('电源控制器主机地址无效');
        }
        $host = '';
    }
    $port = (int)($d['port'] ?? 80);
    if ($port < 1 || $port > 65535) {
        $port = 80;
    }
    $channel = (int)($d['channel'] ?? 0);
    $channel = max(0, min(32, $channel));
    $entity = trim((string)($d['entity'] ?? ''));
    if (mb_strlen($entity) > 100) {
        $entity = mb_substr($entity, 0, 100);
    }
    $user = trim((string)($d['user'] ?? ''));
    if (mb_strlen($user) > 100) {
        $user = mb_substr($user, 0, 100);
    }
    $pass = (string)($d['pass'] ?? '');
    if (($in['pass'] ?? '') === '***') {
        $pass = (string)($base['pass'] ?? '');
    }
    $token = (string)($d['token'] ?? '');
    if (($in['token'] ?? '') === '***') {
        $token = (string)($base['token'] ?? '');
    }
    $urls = [];
    foreach (['on_url', 'off_url', 'status_url'] as $k) {
        $u = trim((string)($d[$k] ?? ''));
        if ($u !== '' && !preg_match('#^https?://#i', $u)) {
            if ($strict) {
                throw new RuntimeException('电源控制 URL 必须以 http:// 或 https:// 开头');
            }
            $u = '';
        }
        $urls[$k] = $u;
    }
    $method = strtoupper(trim((string)($d['method'] ?? 'GET')));
    if (!in_array($method, ['GET', 'POST'], true)) {
        $method = 'GET';
    }
    $offDelay = (int)($d['off_delay'] ?? 6);
    $offDelay = max(3, min(60, $offDelay));
    $cycleAfter = (int)($d['cycle_after'] ?? 900);
    $cycleAfter = max(120, min(86400, $cycleAfter));
    $maxCycles = (int)($d['max_cycles'] ?? 1);
    $maxCycles = max(0, min(10, $maxCycles));

    return [
        'type' => $type,
        'scheme' => $scheme,
        'host' => $host,
        'port' => $port,
        'channel' => $channel,
        'entity' => $entity,
        'user' => $user,
        'pass' => $pass,
        'token' => $token,
        'on_url' => $urls['on_url'],
        'off_url' => $urls['off_url'],
        'status_url' => $urls['status_url'],
        'method' => $method,
        'off_delay' => $offDelay,
        'wol_after' => tn_bool($d['wol_after'] ?? true),
        'auto_cycle' => tn_bool($d['auto_cycle'] ?? false),
        'cycle_after' => $cycleAfter,
        'max_cycles' => $maxCycles,
        'tls_insecure' => tn_bool($d['tls_insecure'] ?? false),
    ];
}

function tn_power_configured(array $d): bool
{
    $p = is_array($d['power'] ?? null) ? $d['power'] : [];
    if (($p['type'] ?? 'none') === 'none') {
        return false;
    }
    return trim((string)($p['host'] ?? '')) !== ''
        || trim((string)($p['on_url'] ?? '')) !== ''
        || trim((string)($p['off_url'] ?? '')) !== ''
        || trim((string)($p['status_url'] ?? '')) !== '';
}

function tn_devices_defaults(): array
{
    $now = time();
    return [
        'version' => 1,
        'items' => [[
            'id' => 'pc-197',
            'name' => '本机 · xgx-MS-7B89',
            'type' => 'pc',
            'ip' => '192.168.31.197',
            'mac' => '2C:F0:5D:3D:50:32',
            'broadcast' => '',
            'wol_port' => 9,
            'check_port' => 0,
            'auto_wake' => true,
            'wake_cooldown' => 600,
            'vnc_enabled' => true,
            'vnc_host' => '192.168.31.197',
            'vnc_port' => 5900,
            'vnc_token' => tn_random_id(16),
            'power' => tn_power_defaults(),
            'notes' => '开发机 · camstream / DoorVision',
            'created' => $now,
            'updated' => $now,
        ]],
    ];
}

/**
 * Normalize one device. In strict mode invalid input throws RuntimeException;
 * while loading the stored file, invalid entries are skipped instead.
 */
function tn_device_normalize(array $in, ?array $existing = null, bool $strict = false): ?array
{
    $base = $existing ?? [];
    $name = trim((string)($in['name'] ?? $base['name'] ?? ''));
    if ($name === '') {
        if ($strict) {
            throw new RuntimeException('设备名称不能为空');
        }
        $name = '未命名设备';
    }
    if (mb_strlen($name) > 60) {
        $name = mb_substr($name, 0, 60);
    }

    $ip = trim((string)($in['ip'] ?? $base['ip'] ?? ''));
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        if ($strict) {
            throw new RuntimeException('IPv4 地址无效');
        }
        return null;
    }

    $type = strtolower(trim((string)($in['type'] ?? $base['type'] ?? 'pc')));
    if (!in_array($type, TN_DEVICE_TYPES, true)) {
        $type = 'other';
    }

    $mac = tn_device_mac_norm((string)($in['mac'] ?? $base['mac'] ?? ''));
    if ($mac === '' && $strict && trim((string)($in['mac'] ?? '')) !== '') {
        throw new RuntimeException('MAC 地址格式应为 00:11:22:33:44:55');
    }

    $broadcast = trim((string)($in['broadcast'] ?? $base['broadcast'] ?? ''));
    if ($broadcast !== '' && !filter_var($broadcast, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        if ($strict) {
            throw new RuntimeException('广播地址无效');
        }
        $broadcast = '';
    }

    $wolPort = (int)($in['wol_port'] ?? $base['wol_port'] ?? 9);
    if ($wolPort < 1 || $wolPort > 65535) {
        $wolPort = 9;
    }
    $checkPort = (int)($in['check_port'] ?? $base['check_port'] ?? 0);
    if ($checkPort < 0 || $checkPort > 65535) {
        $checkPort = 0;
    }
    $autoWake = tn_bool($in['auto_wake'] ?? $base['auto_wake'] ?? false);
    $cooldown = (int)($in['wake_cooldown'] ?? $base['wake_cooldown'] ?? 600);
    $cooldown = max(60, min(86400, $cooldown));

    $vncEnabled = tn_bool($in['vnc_enabled'] ?? $base['vnc_enabled'] ?? false);
    $vncHost = trim((string)($in['vnc_host'] ?? $base['vnc_host'] ?? ''));
    if ($vncHost === '') {
        $vncHost = $ip;
    }
    if (!filter_var($vncHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && !preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?$/', $vncHost)) {
        if ($strict) {
            throw new RuntimeException('VNC 主机地址无效');
        }
        $vncHost = $ip;
    }
    $vncPort = (int)($in['vnc_port'] ?? $base['vnc_port'] ?? 5900);
    if ($vncPort < 1 || $vncPort > 65535) {
        $vncPort = 5900;
    }

    // Tokens are only ever returned by devices.vnc, never by devices.list.
    $token = strtolower(trim((string)($in['vnc_token'] ?? $base['vnc_token'] ?? '')));
    if (!preg_match('/^[a-f0-9]{32,64}$/', $token)) {
        $token = tn_random_id(16);
    }

    $id = trim((string)($in['id'] ?? $base['id'] ?? ''));
    if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $id)) {
        $id = 'dev-' . substr(tn_random_id(4), 0, 8);
    }

    $power = tn_power_normalize(
        is_array($in['power'] ?? null) ? $in['power'] : [],
        is_array($base['power'] ?? null) ? $base['power'] : [],
        $strict
    );

    $notes = trim((string)($in['notes'] ?? $base['notes'] ?? ''));
    if (mb_strlen($notes) > 500) {
        $notes = mb_substr($notes, 0, 500);
    }

    return [
        'id' => $id,
        'name' => $name,
        'type' => $type,
        'ip' => $ip,
        'mac' => $mac,
        'broadcast' => $broadcast,
        'wol_port' => $wolPort,
        'check_port' => $checkPort,
        'auto_wake' => $autoWake,
        'wake_cooldown' => $cooldown,
        'vnc_enabled' => $vncEnabled,
        'vnc_host' => $vncHost,
        'vnc_port' => $vncPort,
        'vnc_token' => $token,
        'power' => $power,
        'notes' => $notes,
        'created' => (int)($in['created'] ?? $base['created'] ?? time()),
        'updated' => (int)($in['updated'] ?? time()),
    ];
}

function tn_devices_save(array $data): bool
{
    $data['version'] = 1;
    $data['items'] = array_values($data['items'] ?? []);
    $seen = [];
    foreach ($data['items'] as &$item) {
        $id = (string)($item['id'] ?? '');
        if (isset($seen[$id])) {
            $id .= '-' . substr(tn_random_id(2), 0, 4);
            $item['id'] = $id;
        }
        $seen[$id] = true;
    }
    unset($item);

    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    $tmp = TN_DEVICES_FILE . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, TN_DEVICES_FILE)) {
        @unlink($tmp);
        return false;
    }
    $GLOBALS['tn_devices_cache'] = $data;
    return true;
}

function tn_devices_load(bool $reload = false): array
{
    if (!$reload && isset($GLOBALS['tn_devices_cache'])) {
        return $GLOBALS['tn_devices_cache'];
    }
    $data = tn_read_json(TN_DEVICES_FILE);
    if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
        $data = tn_devices_defaults();
        tn_devices_save($data);
        return $GLOBALS['tn_devices_cache'];
    }
    $items = [];
    $changed = false;
    foreach ($data['items'] as $raw) {
        if (!is_array($raw)) {
            $changed = true;
            continue;
        }
        $item = tn_device_normalize($raw, null, false);
        if ($item === null) {
            $changed = true;
            continue;
        }
        if (json_encode($item) !== json_encode($raw)) {
            $changed = true;
        }
        $items[] = $item;
    }
    if (!$items) {
        $data = tn_devices_defaults();
        tn_devices_save($data);
        return $GLOBALS['tn_devices_cache'];
    }
    $clean = ['version' => 1, 'items' => $items];
    if ($changed) {
        tn_devices_save($clean);
    }
    $GLOBALS['tn_devices_cache'] = $clean;
    return $clean;
}

function tn_device_public(array $d): array
{
    $out = $d;
    $out['vnc_token_set'] = !empty($d['vnc_token']);
    unset($out['vnc_token']);
    if (isset($out['power']) && is_array($out['power'])) {
        $out['power']['pass_set'] = (string)($out['power']['pass'] ?? '') !== '';
        $out['power']['token_set'] = (string)($out['power']['token'] ?? '') !== '';
        unset($out['power']['pass'], $out['power']['token']);
    }
    return $out;
}

function tn_devices_find(array $data, string $id): ?array
{
    foreach (($data['items'] ?? []) as $item) {
        if ((string)($item['id'] ?? '') === $id) {
            return $item;
        }
    }
    return null;
}

function tn_devices_state_load(): array
{
    $data = tn_read_json(TN_DEVICES_STATE);
    if (!is_array($data)) {
        return ['updated' => 0, 'items' => []];
    }
    if (!isset($data['items']) || !is_array($data['items'])) {
        $data['items'] = [];
    }
    return $data;
}

function tn_devices_state_save(array $state): bool
{
    @mkdir(TN_DEVICES_DIR, 0777, true);
    $state['updated'] = time();
    return tn_write_json(TN_DEVICES_STATE, $state);
}

function tn_ip_broadcast(string $ip, int $prefix): string
{
    $long = ip2long($ip);
    if ($long === false) {
        return '';
    }
    $prefix = max(0, min(32, $prefix));
    $mask = $prefix === 0 ? 0 : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
    return long2ip(($long & $mask) | (~$mask & 0xFFFFFFFF));
}

function tn_lan_info(): ?array
{
    $net = tn_network_info();
    $interfaces = $net['interfaces'] ?? [];
    $candidates = [];
    foreach ($interfaces as $if) {
        if (!empty($if['virtual']) || ($if['scope'] ?? '') !== 'global') {
            continue;
        }
        if (!filter_var($if['ip'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            continue;
        }
        if (str_starts_with((string)$if['ip'], '127.')) {
            continue;
        }
        $candidates[(string)$if['name']] = $if;
    }
    if (!$candidates) {
        return null;
    }
    $chosen = reset($candidates);
    [$rc, $route] = tn_cmd(['ip', 'route', 'get', '1.1.1.1'], 3);
    if ($rc === 0 && preg_match('/\bdev\s+(\S+)/', $route, $m) && isset($candidates[$m[1]])) {
        $chosen = $candidates[$m[1]];
    }
    $ip = (string)$chosen['ip'];
    $prefix = (int)($chosen['prefix'] ?? 24);
    return [
        'iface' => (string)$chosen['name'],
        'ip' => $ip,
        'prefix' => $prefix,
        'network' => long2ip(ip2long($ip) & ($prefix === 0 ? 0 : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF))),
        'broadcast' => tn_ip_broadcast($ip, $prefix),
        'mac' => (string)($chosen['mac'] ?? ''),
    ];
}

function tn_wol_packet(string $mac): string
{
    $hex = str_replace([':', '-', ' '], '', strtoupper($mac));
    if (!preg_match('/^[0-9A-F]{12}$/', $hex)) {
        throw new RuntimeException('MAC 地址无效');
    }
    return str_repeat("\xFF", 6) . str_repeat((string)hex2bin($hex), 16);
}

/** @return array{ok:bool,sent:array,targets:array,ports:array,bytes:int} */
function tn_wol_send(string $mac, array $targets, array $ports): array
{
    $packet = tn_wol_packet($mac);
    $targets = array_values(array_unique(array_filter($targets, static fn($v) => is_string($v) && $v !== '')));
    $ports = array_values(array_unique(array_map('intval', $ports)));
    $ports = array_values(array_filter($ports, static fn($p) => $p > 0 && $p <= 65535));
    if (!$targets || !$ports) {
        throw new RuntimeException('没有可用的广播地址');
    }
    $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if (!$sock) {
        throw new RuntimeException('无法创建 UDP 套接字');
    }
    @socket_set_option($sock, SOL_SOCKET, SO_BROADCAST, 1);
    @socket_set_option($sock, SOL_SOCKET, SO_REUSEADDR, 1);
    $sent = [];
    $ok = false;
    foreach ($ports as $port) {
        foreach ($targets as $target) {
            $n = @socket_sendto($sock, $packet, strlen($packet), 0, $target, $port);
            $err = $n === false ? socket_last_error($sock) : 0;
            if ($n !== false && $n > 0) {
                $ok = true;
            }
            $sent[] = [
                'target' => $target,
                'port' => $port,
                'bytes' => $n === false ? 0 : $n,
                'error' => $err ? socket_strerror($err) : '',
            ];
            if ($err) {
                @socket_clear_error($sock);
            }
        }
    }
    @socket_close($sock);
    return ['ok' => $ok, 'sent' => $sent, 'targets' => $targets, 'ports' => $ports, 'bytes' => strlen($packet)];
}

function tn_devices_wol_targets(array $d, ?array $lan): array
{
    $targets = ['255.255.255.255'];
    $ip = (string)($d['ip'] ?? '');
    if ($ip !== '') {
        $targets[] = $ip;
    }
    $broadcast = trim((string)($d['broadcast'] ?? ''));
    if ($broadcast !== '' && filter_var($broadcast, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $targets[] = $broadcast;
    }
    if ($lan) {
        if (!empty($lan['broadcast'])) {
            $targets[] = (string)$lan['broadcast'];
        }
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $b = tn_ip_broadcast($ip, (int)($lan['prefix'] ?? 24));
            if ($b !== '') {
                $targets[] = $b;
            }
        }
    }
    return array_values(array_unique($targets));
}

function tn_power_base(array $p): string
{
    $scheme = strtolower(trim((string)($p['scheme'] ?? 'http')));
    if (!in_array($scheme, ['http', 'https'], true)) {
        $scheme = 'http';
    }
    $host = trim((string)($p['host'] ?? ''));
    if ($host === '') {
        throw new RuntimeException('未配置电源控制器主机');
    }
    if (preg_match('#^(https?)://#i', $host, $m)) {
        $scheme = strtolower($m[1]);
        $host = (string)preg_replace('#^https?://#i', '', $host);
    }
    $port = (int)($p['port'] ?? 80);
    $suffix = '';
    if (str_contains($host, '/')) {
        [$host, $suffix] = explode('/', $host, 2);
        $suffix = '/' . $suffix;
    }
    if (preg_match('/^(.+):(\d{1,5})$/', $host, $m)) {
        $host = $m[1];
        $port = (int)$m[2];
    }
    if ($port < 1 || $port > 65535) {
        $port = $scheme === 'https' ? 443 : 80;
    }
    $default = $scheme === 'https' ? 443 : 80;
    $base = $scheme . '://' . $host;
    if ($port !== $default) {
        $base .= ':' . $port;
    }
    return rtrim($base . $suffix, '/');
}

/** Build the on/off/status URL for the configured smart plug / relay. */
function tn_power_url(array $d, string $action): string
{
    $p = is_array($d['power'] ?? null) ? $d['power'] : tn_power_defaults();
    $type = (string)($p['type'] ?? 'none');
    if ($type === 'none') {
        throw new RuntimeException('该设备未配置电源控制');
    }
    $channel = max(0, (int)($p['channel'] ?? 0));
    $entity = trim((string)($p['entity'] ?? ''));
    if ($type === 'generic') {
        $key = $action === 'on' ? 'on_url' : ($action === 'off' ? 'off_url' : 'status_url');
        $url = trim((string)($p[$key] ?? ''));
        if ($url === '') {
            throw new RuntimeException('通用电源控制缺少 ' . $key);
        }
        $base = '';
        if (str_contains($url, '{base}') || str_starts_with($url, '/') || !preg_match('#^https?://#i', $url)) {
            try {
                $base = tn_power_base($p);
            } catch (Throwable $e) {
                $base = '';
            }
        }
        if (str_starts_with($url, '/')) {
            if ($base === '') {
                throw new RuntimeException('主机未配置，无法补全相对 URL');
            }
            $url = $base . $url;
        } elseif (!preg_match('#^https?://#i', $url)) {
            if ($base === '') {
                throw new RuntimeException('主机未配置，无法补全相对 URL');
            }
            $url = $base . '/' . ltrim($url, '/');
        }
        return str_replace(
            ['{base}', '{host}', '{port}', '{channel}', '{entity}', '{state}'],
            [$base, (string)($p['host'] ?? ''), (string)(int)($p['port'] ?? 80), (string)$channel, rawurlencode($entity), $action === 'on' ? 'on' : ($action === 'off' ? 'off' : '')],
            $url
        );
    }

    $base = tn_power_base($p);
    if ($type === 'tasmota') {
        $ch = $channel > 0 ? 'Power' . ($channel + 1) : 'Power';
        if ($action === 'status') {
            return $base . '/cm?cmnd=' . $ch;
        }
        return $base . '/cm?cmnd=' . $ch . '%20' . ($action === 'on' ? 'On' : 'Off');
    }
    if ($type === 'shelly1') {
        if ($action === 'status') {
            return $base . '/status';
        }
        return $base . '/relay/' . $channel . '?turn=' . ($action === 'on' ? 'on' : 'off');
    }
    if ($type === 'shelly2') {
        if ($action === 'status') {
            return $base . '/rpc/Switch.GetStatus?id=' . $channel;
        }
        return $base . '/rpc/Switch.Set?id=' . $channel . '&on=' . ($action === 'on' ? 'true' : 'false');
    }
    if ($type === 'esphome') {
        $name = $entity !== '' ? rawurlencode($entity) : (string)$channel;
        if ($action === 'status') {
            return $base . '/switch/' . $name;
        }
        return $base . '/switch/' . $name . '/turn_' . ($action === 'on' ? 'on' : 'off');
    }
    throw new RuntimeException('不支持的电源控制类型');
}

/** @return array{ok:bool,status:int,body:string,error:string} */
function tn_power_http(string $url, string $method, array $p): array
{
    $method = strtoupper($method) === 'POST' ? 'POST' : 'GET';
    $timeoutMs = 3500;
    $connectMs = 1500;
    $user = (string)($p['user'] ?? '');
    $pass = (string)($p['pass'] ?? '');
    $token = (string)($p['token'] ?? '');
    $insecure = tn_bool($p['tls_insecure'] ?? false);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'curl init failed'];
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => $connectMs,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_USERAGENT => 'TankNAS/' . (defined('TN_VERSION') ? TN_VERSION : '1.6'),
            CURLOPT_SSL_VERIFYPEER => !$insecure,
            CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
            CURLOPT_HTTPHEADER => ['Expect:'],
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        if ($user !== '') {
            $opts[CURLOPT_USERPWD] = $user . ':' . $pass;
            $opts[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
        }
        if ($token !== '') {
            $opts[CURLOPT_HTTPHEADER][] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        $ok = $errno === 0 && $code >= 200 && $code < 400;
        return ['ok' => $ok, 'status' => $code, 'body' => is_string($body) ? substr($body, 0, 8192) : '', 'error' => $err];
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'timeout' => 4,
        'ignore_errors' => true,
        'header' => ($user !== '' ? 'Authorization: Basic ' . base64_encode($user . ':' . $pass) . "\r\n" : '')
            . ($token !== '' ? 'Authorization: Bearer ' . $token . "\r\n" : ''),
    ], 'ssl' => ['verify_peer' => !$insecure, 'verify_peer_name' => !$insecure]]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $code = (int)$m[1];
    }
    return ['ok' => $body !== false && $code >= 200 && $code < 400, 'status' => $code, 'body' => is_string($body) ? substr($body, 0, 8192) : '', 'error' => $body === false ? 'request failed' : ''];
}

function tn_power_value_to_state($v): ?string
{
    if (is_bool($v)) {
        return $v ? 'on' : 'off';
    }
    if (is_int($v) || is_float($v)) {
        return $v ? 'on' : 'off';
    }
    if (is_string($v)) {
        $s = strtolower(trim($v));
        if (in_array($s, ['on', 'true', '1', 'yes', 'enabled', 'open'], true)) {
            return 'on';
        }
        if (in_array($s, ['off', 'false', '0', 'no', 'disabled', 'close', 'closed'], true)) {
            return 'off';
        }
    }
    return null;
}

function tn_power_parse_any(string $body): string
{
    $raw = trim($body);
    $s = tn_power_value_to_state($raw);
    if ($s !== null) {
        return $s;
    }
    $j = json_decode($raw, true);
    if (is_array($j)) {
        $keys = ['ison', 'output', 'power', 'state', 'value', 'relay', 'enabled', 'on'];
        $walk = static function ($arr, int $depth) use (&$walk, $keys): ?string {
            if ($depth > 4 || !is_array($arr)) {
                return null;
            }
            foreach ($keys as $k) {
                if (array_key_exists($k, $arr)) {
                    $v = tn_power_value_to_state($arr[$k]);
                    if ($v !== null) {
                        return $v;
                    }
                }
            }
            foreach ($arr as $v) {
                if (is_array($v)) {
                    $r = $walk($v, $depth + 1);
                    if ($r !== null) {
                        return $r;
                    }
                }
            }
            return null;
        };
        $r = $walk($j, 0);
        if ($r !== null) {
            return $r;
        }
    }
    if (preg_match('/\b(ON|OFF)\b/i', $raw, $m)) {
        return strtoupper($m[1]) === 'ON' ? 'on' : 'off';
    }
    return 'unknown';
}

function tn_power_parse_state(array $d, string $body): string
{
    $p = is_array($d['power'] ?? null) ? $d['power'] : [];
    $type = (string)($p['type'] ?? 'none');
    $channel = max(0, (int)($p['channel'] ?? 0));
    $j = json_decode($body, true);
    if ($type === 'tasmota' && is_array($j)) {
        $key = $channel > 0 ? 'POWER' . ($channel + 1) : 'POWER';
        $v = tn_power_value_to_state($j[$key] ?? $j['POWER'] ?? null);
        if ($v !== null) {
            return $v;
        }
    }
    if ($type === 'shelly1' && is_array($j)) {
        $relays = $j['relays'] ?? [];
        if (is_array($relays)) {
            $relay = $relays[$channel] ?? reset($relays);
            if (is_array($relay)) {
                $v = tn_power_value_to_state($relay['ison'] ?? null);
                if ($v !== null) {
                    return $v;
                }
            }
        }
    }
    if ($type === 'shelly2' && is_array($j)) {
        $v = tn_power_value_to_state($j['output'] ?? $j['ison'] ?? null);
        if ($v !== null) {
            return $v;
        }
    }
    return tn_power_parse_any($body);
}

/** @return array{ok:bool,state:string,status:int,raw:string,error:string} */
function tn_power_state(array $d): array
{
    if (!tn_power_configured($d)) {
        return ['ok' => false, 'state' => 'none', 'status' => 0, 'raw' => '', 'error' => '未配置电源控制'];
    }
    try {
        $url = tn_power_url($d, 'status');
        $p = is_array($d['power'] ?? null) ? $d['power'] : [];
        $method = (($p['type'] ?? '') === 'generic') ? (string)($p['method'] ?? 'GET') : 'GET';
        $r = tn_power_http($url, $method, $p);
        return [
            'ok' => $r['ok'],
            'state' => $r['ok'] ? tn_power_parse_state($d, $r['body']) : 'unknown',
            'status' => $r['status'],
            'raw' => substr($r['body'], 0, 300),
            'error' => (string)$r['error'],
        ];
    } catch (Throwable $e) {
        return ['ok' => false, 'state' => 'unknown', 'status' => 0, 'raw' => '', 'error' => $e->getMessage()];
    }
}

/** @return array{ok:bool,action:string,status:int,body:string,error:string} */
function tn_power_set(array $d, bool $on): array
{
    if (!tn_power_configured($d)) {
        throw new RuntimeException('该设备未配置电源控制');
    }
    $p = is_array($d['power'] ?? null) ? $d['power'] : [];
    $action = $on ? 'on' : 'off';
    $url = tn_power_url($d, $action);
    $method = (($p['type'] ?? '') === 'generic') ? (string)($p['method'] ?? 'GET') : 'GET';
    $r = tn_power_http($url, $method, $p);
    return [
        'ok' => $r['ok'],
        'action' => $action,
        'status' => $r['status'],
        'body' => substr($r['body'], 0, 300),
        'error' => (string)$r['error'],
    ];
}

/** Send a magic packet; used by wake and power-cycle. */
function tn_device_send_magic(array $d): array
{
    if ((string)($d['mac'] ?? '') === '') {
        return ['ok' => false, 'error' => '没有配置 MAC 地址', 'targets' => [], 'ports' => []];
    }
    $lan = tn_lan_info();
    $targets = tn_devices_wol_targets($d, $lan);
    $ports = [(int)($d['wol_port'] ?? 9), 9];
    try {
        return tn_wol_send((string)$d['mac'], $targets, $ports);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'targets' => $targets, 'ports' => $ports];
    }
}

/**
 * Power-cycle a device through its smart plug / relay, then optionally WoL.
 * Manual calls persist state; the watcher passes $persist=false and updates
 * the batch state itself.
 */
function tn_power_cycle(array $d, ?int $offDelay = null, bool $persist = true, string $trigger = 'manual'): array
{
    if (!tn_power_configured($d)) {
        throw new RuntimeException('该设备未配置电源控制');
    }
    $p = is_array($d['power'] ?? null) ? $d['power'] : [];
    $delay = $offDelay ?? (int)($p['off_delay'] ?? 6);
    $delay = max(3, min(60, $delay));
    $steps = [];
    $before = tn_power_state($d);
    $steps[] = ['step' => 'status', 'ok' => $before['ok'], 'state' => $before['state'], 'error' => $before['error']];

    if ($before['state'] !== 'off') {
        $off = tn_power_set($d, false);
        $steps[] = ['step' => 'off', 'ok' => $off['ok'], 'status' => $off['status'], 'error' => $off['error']];
        if (!$off['ok']) {
            return ['ok' => false, 'error' => '断电失败：' . ($off['error'] !== '' ? $off['error'] : 'HTTP ' . $off['status']), 'steps' => $steps, 'off_delay' => $delay];
        }
        sleep($delay);
    }
    $on = tn_power_set($d, true);
    $steps[] = ['step' => 'on', 'ok' => $on['ok'], 'status' => $on['status'], 'error' => $on['error']];
    if (!$on['ok']) {
        return ['ok' => false, 'error' => '上电失败：' . ($on['error'] !== '' ? $on['error'] : 'HTTP ' . $on['status']), 'steps' => $steps, 'off_delay' => $delay];
    }
    sleep(2);
    $wol = null;
    if (!empty($p['wol_after']) && (string)($d['mac'] ?? '') !== '') {
        $wol = tn_device_send_magic($d);
        $steps[] = ['step' => 'wol', 'ok' => (bool)($wol['ok'] ?? false), 'targets' => $wol['targets'] ?? []];
    }

    if ($persist) {
        $state = tn_devices_state_load();
        $id = (string)$d['id'];
        $s = is_array($state['items'][$id] ?? null) ? $state['items'][$id] : [];
        $s['last_power_cycle'] = time();
        $s['power_cycles'] = (int)($s['power_cycles'] ?? 0) + 1;
        $s['power_state'] = 'unknown';
        $s['last_wake'] = time();
        $s['last_wake_trigger'] = 'power_cycle';
        $state['items'][$id] = $s;
        tn_devices_state_save($state);
        tn_devices_log("强制重启 {$d['name']} ({$d['ip']}) trigger={$trigger} off_delay={$delay}s");
        if ($trigger !== 'auto') {
            tn_audit('devices.power.cycle', ['id' => $id, 'name' => $d['name'], 'ip' => $d['ip'], 'off_delay' => $delay], true);
        }
    }

    return ['ok' => true, 'steps' => $steps, 'wol' => $wol, 'off_delay' => $delay];
}

function tn_device_wake(array $d, string $trigger = 'manual'): array
{
    if (($d['mac'] ?? '') === '') {
        throw new RuntimeException('该设备没有配置 MAC 地址');
    }
    $power = null;
    if (tn_power_configured($d)) {
        $power = tn_power_state($d);
        if (($power['state'] ?? '') === 'off') {
            $on = tn_power_set($d, true);
            $power['power_on_attempt'] = $on;
            if (!$on['ok']) {
                throw new RuntimeException('智能插座上电失败：' . ($on['error'] !== '' ? $on['error'] : 'HTTP ' . $on['status']));
            }
            $power['state'] = 'on';
            $power['ok'] = true;
            sleep(2);
        }
    }
    $res = tn_device_send_magic($d);
    if (empty($res['ok'])) {
        throw new RuntimeException('魔术包发送失败' . (!empty($res['error']) ? '：' . $res['error'] : ''));
    }
    $targets = $res['targets'] ?? [];

    $state = tn_devices_state_load();
    $id = (string)$d['id'];
    $s = is_array($state['items'][$id] ?? null) ? $state['items'][$id] : [];
    $s['last_wake'] = time();
    $s['last_wake_trigger'] = $trigger;
    $s['wake_count'] = (int)($s['wake_count'] ?? 0) + 1;
    $state['items'][$id] = $s;
    tn_devices_state_save($state);

    tn_devices_log("发送魔术包 {$d['name']} ({$d['ip']}) trigger={$trigger} targets=" . implode(',', $targets));
    if ($trigger !== 'auto') {
        tn_audit('devices.wake', ['id' => $id, 'name' => $d['name'], 'ip' => $d['ip']], true);
    }
    return $res + ['device' => tn_device_public($d), 'power' => $power];
}

function tn_device_ping(string $ip, int $timeout = 1): ?float
{
    [$rc, $out] = tn_cmd(['ping', '-c', '1', '-W', (string)max(1, $timeout), '-n', $ip], max(3, $timeout + 2));
    if ($rc !== 0) {
        return null;
    }
    if (preg_match('/time[=<]([0-9.]+)\s*ms/i', $out, $m)) {
        return (float)$m[1];
    }
    return 0.0;
}

function tn_device_port_open(string $host, int $port, float $timeout = 1.0): bool
{
    if ($port < 1 || $port > 65535 || $host === '') {
        return false;
    }
    $fp = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, $timeout);
    if ($fp) {
        @fclose($fp);
        return true;
    }
    return false;
}

function tn_device_arp_mac(string $ip): string
{
    [$rc, $out] = tn_cmd(['ip', 'neigh', 'show', $ip], 3);
    if ($rc === 0 && preg_match('/\blladdr\s+([0-9a-f]{2}(?::[0-9a-f]{2}){5})\b/i', $out, $m)) {
        return strtoupper($m[1]);
    }
    foreach (@file('/proc/net/arp') ?: [] as $line) {
        if (preg_match('/^\s*' . preg_quote($ip, '/') . '\s+\S+\s+\S+\s+([0-9a-f]{2}(?::[0-9a-f]{2}){5})\b/i', $line, $m)) {
            return strtoupper($m[1]);
        }
    }
    return '';
}

/** Probe one device without touching persisted state. */
function tn_device_probe(array $d, ?array $lan = null): array
{
    $ip = (string)$d['ip'];
    $latency = tn_device_ping($ip);
    $via = $latency !== null ? 'ping' : '';
    $portOpen = false;
    $checkPort = (int)($d['check_port'] ?? 0);
    if ($latency === null && $checkPort > 0) {
        $portOpen = tn_device_port_open($ip, $checkPort);
        if ($portOpen) {
            $via = 'tcp';
        }
    }
    $online = $latency !== null || $portOpen;
    $vncOpen = false;
    if (!empty($d['vnc_enabled'])) {
        $vncOpen = tn_device_port_open((string)($d['vnc_host'] ?: $ip), (int)($d['vnc_port'] ?: 5900), 1.0);
        if ($vncOpen && $latency === null) {
            $online = true;
            $via = $via ?: 'vnc';
        }
    }
    $powerState = 'none';
    $powerError = '';
    if (tn_power_configured($d)) {
        $ps = tn_power_state($d);
        $powerState = (string)($ps['state'] ?? 'unknown');
        $powerError = (string)($ps['error'] ?? '');
    }
    return [
        'online' => $online,
        'latency' => $latency,
        'via' => $via,
        'port_open' => $portOpen,
        'vnc_open' => $vncOpen,
        'mac_seen' => tn_device_arp_mac($ip),
        'power_state' => $powerState,
        'power_error' => $powerError,
    ];
}

/**
 * Check all devices, merge runtime state and optionally auto-wake offline ones.
 * A lock keeps the watcher and an on-demand API check from stepping on each other.
 */
function tn_devices_check_all(bool $autoWake = false, ?string $onlyId = null): array
{
    @mkdir(TN_DEVICES_DIR, 0777, true);
    $lockPath = TN_DEVICES_DIR . '/check.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock && !@flock($lock, LOCK_EX | LOCK_NB)) {
        @fclose($lock);
        $state = tn_devices_state_load();
        return ['busy' => true, 'checked' => 0, 'updated' => (int)($state['updated'] ?? 0), 'items' => $state['items'], 'lan' => tn_lan_info()];
    }

    $data = tn_devices_load(true);
    $state = tn_devices_state_load();
    $items = is_array($state['items'] ?? null) ? $state['items'] : [];
    $ids = array_map(static fn($d) => (string)$d['id'], $data['items']);
    foreach (array_keys($items) as $stale) {
        if (!in_array((string)$stale, $ids, true)) {
            unset($items[$stale]);
        }
    }
    $lan = tn_lan_info();
    $now = time();
    $checked = 0;

    foreach ($data['items'] as $d) {
        if ($onlyId !== null && (string)$d['id'] !== $onlyId) {
            continue;
        }
        $probe = tn_device_probe($d, $lan);
        $prev = is_array($items[$d['id']] ?? null) ? $items[$d['id']] : [];
        $powerState = (string)($probe['power_state'] ?? 'none');
        $s = array_merge($prev, [
            'online' => $probe['online'],
            'latency' => $probe['latency'],
            'via' => $probe['via'],
            'port_open' => $probe['port_open'],
            'vnc_open' => $probe['vnc_open'],
            'checked_at' => $now,
            'mac_seen' => $probe['mac_seen'] !== '' ? $probe['mac_seen'] : (string)($prev['mac_seen'] ?? ''),
            'power_state' => $powerState,
            'power_on' => $powerState === 'on' ? true : ($powerState === 'off' ? false : null),
            'power_error' => (string)($probe['power_error'] ?? ''),
            'power_checked_at' => $now,
        ]);
        if ($probe['online']) {
            $s['last_seen'] = $now;
            if (empty($prev['online'])) {
                $s['online_since'] = $now;
                $s['wake_count'] = 0;
                unset($s['offline_since']);
                tn_devices_log("上线 {$d['name']} ({$d['ip']}) via={$probe['via']}");
            }
            unset($s['offline_since']);
            $s['power_cycles'] = 0;
        } else {
            if (!empty($prev['online'])) {
                $s['offline_since'] = $now;
                tn_devices_log("离线 {$d['name']} ({$d['ip']})");
            } elseif (empty($s['offline_since'])) {
                $s['offline_since'] = $now;
            }
            if (!empty($prev['online_since'])) {
                $s['online_since'] = (int)$prev['online_since'];
            }
        }

        if ($autoWake && !$probe['online'] && !empty($d['auto_wake']) && (string)$d['mac'] !== '') {
            $p = is_array($d['power'] ?? null) ? $d['power'] : tn_power_defaults();
            $since = (int)($s['offline_since'] ?? $now);
            $lastWake = (int)($s['last_wake'] ?? 0);
            $attempts = (int)($s['wake_count'] ?? 0);
            $cooldown = max(60, (int)($d['wake_cooldown'] ?? 600));
            if ($attempts >= 4) {
                $cooldown = max($cooldown, 1800);
            }

            // If the AC relay reports OFF, turn it on before WoL. This is what
            // makes "wake" work for a machine whose plug was switched off.
            if ($powerState === 'off' && tn_power_configured($d)) {
                try {
                    $on = tn_power_set($d, true);
                    if (!empty($on['ok'])) {
                        $s['power_state'] = 'on';
                        $s['power_on'] = true;
                        $powerState = 'on';
                        tn_devices_log("自动上电 {$d['name']} ({$d['ip']})");
                        sleep(2);
                    } else {
                        tn_devices_log("自动上电失败 {$d['name']}: " . ($on['error'] ?? ''));
                    }
                } catch (Throwable $e) {
                    tn_devices_log("自动上电失败 {$d['name']}: " . $e->getMessage());
                }
            }

            $autoCycle = !empty($p['auto_cycle']);
            $maxCycles = (int)($p['max_cycles'] ?? 1);
            $cycleAfter = max(120, (int)($p['cycle_after'] ?? 900));
            $cycles = (int)($s['power_cycles'] ?? 0);
            $lastCycleAttempt = (int)($s['last_power_cycle_attempt'] ?? 0);
            $wantCycle = $autoCycle && $powerState === 'on' && $maxCycles > 0 && $cycles < $maxCycles
                && $attempts >= 2 && ($now - $since) >= $cycleAfter && ($now - $lastCycleAttempt) >= 300;

            if ($wantCycle) {
                $s['last_power_cycle_attempt'] = $now;
                try {
                    $cy = tn_power_cycle($d, null, false, 'auto');
                    if (!empty($cy['ok'])) {
                        $s['power_cycles'] = $cycles + 1;
                        $s['last_power_cycle'] = $now;
                        $s['last_wake'] = $now;
                        $s['last_wake_trigger'] = 'auto_cycle';
                        $s['wake_count'] = $attempts + 1;
                        $s['power_state'] = 'unknown';
                        $s['power_on'] = null;
                        tn_devices_log("卡死自动断电重启 {$d['name']} ({$d['ip']}) 第 " . ($cycles + 1) . ' 次');
                    } else {
                        tn_devices_log("卡死自动断电重启失败 {$d['name']}: " . ($cy['error'] ?? ''));
                    }
                } catch (Throwable $e) {
                    tn_devices_log("卡死自动断电重启失败 {$d['name']}: " . $e->getMessage());
                }
            } elseif (($now - $since) >= 60 && ($now - $lastWake) >= $cooldown) {
                try {
                    $res = tn_device_send_magic($d);
                    if (!empty($res['ok'])) {
                        $s['last_wake'] = $now;
                        $s['last_wake_trigger'] = 'auto';
                        $s['wake_count'] = $attempts + 1;
                        tn_devices_log("自动唤醒 {$d['name']} ({$d['ip']}) 第 " . ($attempts + 1) . ' 次 targets=' . implode(',', $res['targets'] ?? []));
                    }
                } catch (Throwable $e) {
                    tn_devices_log("自动唤醒失败 {$d['name']}: " . $e->getMessage());
                }
            }
        }

        $items[$d['id']] = $s;
        $checked++;
    }

    $state = ['updated' => $now, 'items' => $items];
    tn_devices_state_save($state);
    if ($lock) {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
    return ['busy' => false, 'checked' => $checked, 'updated' => $now, 'items' => $items, 'lan' => $lan];
}

function tn_devices_summary(): array
{
    $data = tn_devices_load();
    $state = tn_devices_state_load();
    $items = [];
    $online = 0;
    $offline = 0;
    $unknown = 0;
    foreach ($data['items'] as $d) {
        $s = is_array($state['items'][$d['id']] ?? null) ? $state['items'][$d['id']] : [];
        $isOnline = array_key_exists('online', $s) ? (bool)$s['online'] : null;
        if ($isOnline === true) {
            $online++;
        } elseif ($isOnline === false) {
            $offline++;
        } else {
            $unknown++;
        }
        $items[] = [
            'id' => $d['id'],
            'name' => $d['name'],
            'type' => $d['type'],
            'ip' => $d['ip'],
            'online' => $isOnline,
            'vnc_open' => (bool)($s['vnc_open'] ?? false),
            'last_seen' => $s['last_seen'] ?? null,
            'auto_wake' => (bool)$d['auto_wake'],
            'power_configured' => tn_power_configured($d),
            'power_state' => $s['power_state'] ?? null,
            'power_on' => $s['power_on'] ?? null,
        ];
    }
    return [
        'total' => count($items),
        'online' => $online,
        'offline' => $offline,
        'unknown' => $unknown,
        'items' => $items,
        'updated' => (int)($state['updated'] ?? 0),
    ];
}

function tn_devices_scan(): array
{
    $lan = tn_lan_info();
    if ($lan === null) {
        throw new RuntimeException('找不到可用的局域网接口');
    }
    $ip = (string)$lan['ip'];
    $base = substr($ip, 0, (int)strrpos($ip, '.') + 1);
    $iface = (string)$lan['iface'];
    if ($base === '' || !preg_match('/^\d{1,3}(?:\.\d{1,3}){2}\.$/', $base)) {
        throw new RuntimeException('无法推导扫描网段');
    }
    $script = "seq 1 254 | xargs -P 64 -I@ ping -c 1 -W 1 -n '" . $base . "@' >/dev/null 2>&1";
    tn_cmd(['bash', '-c', $script], 25);
    [$rc, $out] = tn_cmd(['ip', 'neigh', 'show', 'dev', $iface], 5);
    if ($rc !== 0) {
        throw new RuntimeException('读取 ARP 表失败');
    }
    $data = tn_devices_load();
    $knownIps = [];
    $knownMacs = [];
    foreach ($data['items'] as $d) {
        $knownIps[(string)$d['ip']] = $d;
        if ((string)$d['mac'] !== '') {
            $knownMacs[strtoupper((string)$d['mac'])] = $d;
        }
    }
    $hosts = [];
    foreach (explode("\n", $out) as $line) {
        if (!preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})\s+(?:dev\s+\S+\s+)?lladdr\s+([0-9a-f]{2}(?::[0-9a-f]{2}){5})\s+(\S+)/i', trim($line), $m)) {
            continue;
        }
        $hip = $m[1];
        $mac = strtoupper($m[2]);
        $state = strtoupper($m[3]);
        if (in_array($state, ['FAILED', 'INCOMPLETE'], true)) {
            continue;
        }
        if (!str_starts_with($hip, $base) || $hip === $ip) {
            continue;
        }
        $known = $knownIps[$hip] ?? $knownMacs[$mac] ?? null;
        $hosts[] = [
            'ip' => $hip,
            'mac' => $mac,
            'state' => $state,
            'known' => $known !== null,
            'known_id' => $known['id'] ?? null,
            'name' => $known['name'] ?? '',
        ];
    }
    usort($hosts, static fn($a, $b) => ip2long($a['ip']) <=> ip2long($b['ip']));
    tn_audit('devices.scan', ['subnet' => $base . '0/24', 'found' => count($hosts)], true);
    return [
        'iface' => $iface,
        'subnet' => $base . '0/24',
        'gateway' => $lan['broadcast'] ?? '',
        'count' => count($hosts),
        'hosts' => $hosts,
    ];
}

function tn_devices_watch_info(): array
{
    $cfg = tn_config();
    $enabled = !isset($cfg['devices']['enabled']) || tn_bool($cfg['devices']['enabled']);
    $interval = (int)($cfg['devices']['watch_interval'] ?? 20);
    $interval = max(5, min(300, $interval));
    $pidFile = '/var/run/tanknas-devices.pid';
    $pid = (int)trim((string)@file_get_contents($pidFile));
    $running = $pid > 0 && @posix_kill($pid, 0);
    $state = tn_devices_state_load();
    return [
        'enabled' => $enabled,
        'interval' => $interval,
        'running' => $running,
        'pid' => $running ? $pid : 0,
        'updated' => (int)($state['updated'] ?? 0),
    ];
}

function tn_devices_gateway_info(): array
{
    $cfg = tn_config();
    $v = $cfg['devices']['vnc'] ?? [];
    $enabled = !isset($v['enabled']) || tn_bool($v['enabled']);
    $port = (int)($v['port'] ?? 6080);
    if ($port < 1024 || $port > 65535) {
        $port = 6080;
    }
    $pidFile = '/var/run/tanknas-vnc.pid';
    $pid = (int)trim((string)@file_get_contents($pidFile));
    $running = $pid > 0 && @posix_kill($pid, 0);
    $vncDir = TN_APP . '/vnc';
    $novnc = is_file($vncDir . '/vnc.html') && is_file($vncDir . '/app/ui.js');
    $version = trim((string)@file_get_contents($vncDir . '/VERSION'));
    $logTail = [];
    $logFile = TN_LOG . '/vnc-gateway.log';
    if (is_file($logFile)) {
        $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $logTail = array_slice($lines, -8);
    }
    return [
        'enabled' => $enabled,
        'port' => $port,
        'bind' => '127.0.0.1',
        'running' => $running,
        'pid' => $running ? $pid : 0,
        'novnc' => $novnc,
        'version' => $version !== '' ? $version : '1.5.0',
        'health_url' => '/wsproxy/' . $port . '/health',
        'log_tail' => $logTail,
    ];
}

function tn_devices_vnc_info(string $id): array
{
    $data = tn_devices_load();
    $d = tn_devices_find($data, $id);
    if ($d === null) {
        throw new RuntimeException('设备不存在');
    }
    if (empty($d['vnc_enabled'])) {
        throw new RuntimeException('该设备未启用 VNC');
    }
    $gw = tn_devices_gateway_info();
    if (!$gw['enabled']) {
        throw new RuntimeException('VNC 网关未启用');
    }
    $token = (string)$d['vnc_token'];
    return [
        'device_id' => $d['id'],
        'name' => $d['name'],
        'vnc_host' => $d['vnc_host'],
        'vnc_port' => $d['vnc_port'],
        'token' => $token,
        'gateway_port' => $gw['port'],
        'gateway_running' => $gw['running'],
        'ws_path' => 'wsproxy/' . $gw['port'] . '/websockify/' . $token,
        'simple_url' => $d['vnc_host'] . ':' . $d['vnc_port'],
    ];
}
