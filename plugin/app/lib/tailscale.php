<?php
/** Native Tailscale control (binary installed on the NAS by the plugin). */
declare(strict_types=1);

const TN_TS_SOCK = '/var/run/tailscale/tailscaled.sock';
const TN_TS_BIN = '/usr/local/sbin/tailscale';
const TN_TS_DAEMON = '/usr/local/sbin/tailscaled';

function tn_ts_config(): array
{
    $cfg = tn_config();
    return is_array($cfg['tailscale'] ?? null) ? $cfg['tailscale'] : ['enabled' => false, 'hostname' => 'tanknas', 'authkey' => ''];
}

function tn_ts_log_tail(int $lines = 40): array
{
    $file = TN_LOG . '/tailscale.log';
    if (!is_file($file)) {
        return [];
    }
    $out = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    return array_slice($out, -$lines);
}

function tn_ts_auth_url(?array $status = null): string
{
    if (is_array($status) && !empty($status['auth_url'])) {
        return (string)$status['auth_url'];
    }
    $log = @file_get_contents(TN_TMP . '/tailscale-up.log');
    if (is_string($log) && preg_match('#https://login\.tailscale\.com/\S+#', $log, $m)) {
        return $m[0];
    }
    return '';
}

function tn_ts_status(): array
{
    $cfg = tn_ts_config();
    $status = [
        'installed' => is_file(TN_TS_BIN) && is_file(TN_TS_DAEMON),
        'daemon' => is_file(TN_TS_DAEMON),
        'enabled' => (bool)($cfg['enabled'] ?? false),
        'hostname' => (string)($cfg['hostname'] ?? 'tanknas'),
        'backend' => 'unavailable',
        'ips' => [],
        'dns_name' => '',
        'version' => '',
        'online' => false,
        'auth_url' => '',
        'peers' => 0,
        'key_expiry' => '',
        'error' => '',
        'urls' => [],
    ];
    if (!is_file(TN_TS_BIN)) {
        $status['error'] = 'Tailscale 未安装';
        return $status;
    }
    [$rc, $out] = tn_cmd([TN_TS_BIN, '--socket=' . TN_TS_SOCK, 'status', '--json'], 12);
    $j = json_decode($out, true);
    if ($rc !== 0 || !is_array($j)) {
        $status['backend'] = 'offline';
        $status['error'] = 'tailscaled 未运行';
        return $status;
    }
    $status['backend'] = (string)($j['BackendState'] ?? 'unknown');
    $status['version'] = (string)($j['Version'] ?? '');
    $status['ips'] = array_values(array_filter((array)($j['TailscaleIPs'] ?? []), 'is_string'));
    $self = is_array($j['Self'] ?? null) ? $j['Self'] : [];
    $status['dns_name'] = rtrim((string)($self['DNSName'] ?? ''), '.');
    $status['online'] = (bool)($self['Online'] ?? false);
    $status['hostname_actual'] = (string)($self['HostName'] ?? '');
    $status['auth_url'] = (string)($j['AuthURL'] ?? '');
    $status['key_expiry'] = (string)($self['KeyExpiry'] ?? '');
    $status['peers'] = is_array($j['Peer'] ?? null) ? count($j['Peer']) : 0;
    $status['urls'] = [];
    if ($status['ips']) {
        $status['urls'][] = 'http://' . $status['ips'][0] . '/TankNAS';
    }
    if ($status['dns_name'] !== '') {
        $status['urls'][] = 'http://' . $status['dns_name'] . '/TankNAS';
    }
    $status['auth_url'] = tn_ts_auth_url(['auth_url' => $status['auth_url']]);
    $status['log'] = tn_ts_log_tail(25);
    return $status;
}

function tn_ts_connect(): array
{
    if (!is_file(TN_TS_BIN) || !is_file(TN_TS_DAEMON)) {
        tn_fail(409, 'not_installed', 'Tailscale 尚未安装到 NAS');
    }
    $cfg = tn_config();
    if (!is_array($cfg['tailscale'] ?? null)) {
        $cfg['tailscale'] = ['enabled' => true, 'hostname' => 'tanknas', 'authkey' => ''];
    }
    $cfg['tailscale']['enabled'] = true;
    tn_config_save($cfg);
    @unlink('/var/tmp/tanknas/tailscale-disabled');
    $script = escapeshellarg(TN_FLASH . '/scripts/tailscale-watch.sh');
    @exec('nohup /bin/bash ' . $script . ' >/dev/null 2>&1 &');
    tn_audit('tailscale.connect');
    return ['started' => true];
}

function tn_ts_disconnect(): array
{
    if (!is_file(TN_TS_BIN)) {
        tn_fail(409, 'not_installed', 'Tailscale 未安装');
    }
    @touch('/var/tmp/tanknas/tailscale-disabled');
    [$rc, $out] = tn_cmd([TN_TS_BIN, '--socket=' . TN_TS_SOCK, 'down'], 20);
    tn_audit('tailscale.disconnect', [], $rc === 0, $out);
    return ['ok' => $rc === 0, 'output' => $out];
}

function tn_ts_enable(bool $enabled): array
{
    $cfg = tn_config();
    $cfg['tailscale']['enabled'] = $enabled;
    if (!tn_config_save($cfg)) {
        tn_fail(500, 'config', '无法保存设置');
    }
    tn_audit('tailscale.enable', ['enabled' => $enabled]);
    if ($enabled) {
        @unlink('/var/tmp/tanknas/tailscale-disabled');
        @exec('nohup /bin/bash ' . escapeshellarg(TN_FLASH . '/scripts/tailscale-watch.sh') . ' >/dev/null 2>&1 &');
    }
    return ['enabled' => $enabled];
}
