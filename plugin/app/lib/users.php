<?php
/** Unraid users + SMB share access matrix (read-only). */
declare(strict_types=1);

require_once __DIR__ . '/storage.php'; // tn_shares

function tn_parse_colon_file(string $path): array
{
    $out = [];
    foreach (@file($path) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $parts = explode(':', $line);
        if (count($parts) < 2) {
            continue;
        }
        $out[$parts[0]] = $parts;
    }
    return $out;
}

function tn_lastlog(): array
{
    $cache = TN_TMP . '/cache/lastlog.json';
    if (is_file($cache) && (time() - (int)@filemtime($cache)) < 120) {
        $c = tn_read_json($cache);
        if (is_array($c)) {
            return $c;
        }
    }
    [$rc, $out] = tn_cmd(['lastlog'], 12);
    $map = [];
    foreach (explode("\n", $out) as $i => $line) {
        if ($i === 0 || trim($line) === '') {
            continue;
        }
        if (!preg_match('/^(\S+)\s+(.*)$/', $line, $m)) {
            continue;
        }
        $name = $m[1];
        $rest = trim($m[2]);
        if (str_contains($rest, 'Never logged in')) {
            $map[$name] = null;
        } elseif (preg_match('/([A-Z][a-z]{2}\s+[A-Z][a-z]{2}\s+\d+\s+\d{2}:\d{2}:\d{2}\s+[+-]\d{4}\s+\d{4})/', $rest, $d)) {
            $map[$name] = $d[1];
        }
    }
    tn_write_json($cache, $map);
    return $map;
}

function tn_expand_user_list(string $list): array
{
    $out = [];
    foreach (explode(',', $list) as $item) {
        $item = trim($item);
        if ($item === '') {
            continue;
        }
        $out[] = $item;
    }
    return $out;
}

function tn_user_access(string $user, array $share): string
{
    if ($user === 'root') {
        return 'rw';
    }
    $sec = $share['smb_security'] ?? 'public';
    if ($sec === 'public' || $sec === 'secure') {
        return 'rw';
    }
    $w = tn_expand_user_list((string)($share['smb_write_list'] ?? ''));
    $r = tn_expand_user_list((string)($share['smb_read_list'] ?? ''));
    if (in_array('*', $w, true) || in_array('@users', $w, true) || in_array($user, $w, true)) {
        return 'rw';
    }
    if (in_array('*', $r, true) || in_array('@users', $r, true) || in_array($user, $r, true)) {
        return 'ro';
    }
    return 'none';
}

function tn_users(): array
{
    $ini = tn_ini(TN_STATE . '/users.ini');
    $passwd = tn_parse_colon_file('/boot/config/passwd');
    $shadow = tn_parse_colon_file('/boot/config/shadow');
    $lastlog = tn_lastlog();
    $shares = tn_shares();

    $out = [];
    foreach ($ini as $name => $u) {
        if (!is_array($u)) {
            continue;
        }
        $name = (string)($u['name'] ?? $name);
        $hash = (string)($shadow[$name][1] ?? '');
        $hasPassword = $hash !== '' && $hash !== '*' && $hash !== '!' && !str_starts_with($hash, '!');
        $access = [];
        $rw = 0;
        foreach ($shares as $s) {
            $mode = tn_user_access($name, $s);
            $access[] = ['share' => $s['name'], 'mode' => $mode];
            if ($mode === 'rw') {
                $rw++;
            }
        }
        $out[] = [
            'name' => $name,
            'desc' => (string)($u['desc'] ?? ''),
            'uid' => (int)($passwd[$name][2] ?? -1),
            'is_root' => $name === 'root',
            'has_password' => $hasPassword,
            'last_login' => $lastlog[$name] ?? null,
            'share_rw_count' => $rw,
            'access' => $access,
        ];
    }

    usort($out, fn($a, $b) => $a['is_root'] === $b['is_root'] ? strcmp($a['name'], $b['name']) : ($a['is_root'] ? -1 : 1));
    return [
        'users' => $out,
        'shares' => array_map(fn($s) => [
            'name' => $s['name'],
            'security' => $s['smb_security'],
            'read_list' => $s['smb_read_list'],
            'write_list' => $s['smb_write_list'],
            'export' => $s['smb_export'],
        ], $shares),
    ];
}
