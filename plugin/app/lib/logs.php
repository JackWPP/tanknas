<?php
/** Log viewers. */
declare(strict_types=1);

function tn_tail_file(string $path, int $lines = 300): array
{
    $lines = max(10, min(5000, $lines));
    if (!is_file($path) || !is_readable($path)) {
        return ['ok' => false, 'lines' => [], 'path' => $path, 'size' => 0];
    }
    [$rc, $out] = tn_cmd(['tail', '-n', (string)$lines, $path], 10);
    return [
        'ok' => $rc === 0,
        'path' => $path,
        'size' => (int)@filesize($path),
        'lines' => $out === '' ? [] : explode("\n", rtrim($out, "\n")),
    ];
}

function tn_syslog(int $lines = 300, string $filter = ''): array
{
    $res = tn_tail_file('/var/log/syslog', $lines);
    if ($filter !== '') {
        $f = mb_strtolower($filter);
        $res['lines'] = array_values(array_filter($res['lines'], fn($l) => mb_stripos($l, $f) !== false));
    }
    $res['filter'] = $filter;
    return $res;
}

function tn_audit_log(int $lines = 300): array
{
    $res = tn_tail_file(TN_LOG . '/audit.log', $lines);
    $res['lines'] = array_reverse($res['lines']);
    return $res;
}

function tn_nginx_errors(int $lines = 200): array
{
    return tn_tail_file('/var/log/nginx/error.log', $lines);
}
