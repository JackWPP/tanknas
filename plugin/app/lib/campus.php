<?php
/**
 * 校园网（北化深澜 Srun）认证管理：状态 / 登录 / 注销 / 号池 / 守护开关 / 日志。
 * 复用 campus/ 下的 srun.py + buct_auth.py（便携 python 运行）。
 */
declare(strict_types=1);

function tn_campus_dir(): string { return TN_FLASH . '/campus'; }
function tn_campus_py(): string { return '/usr/local/python/bin/python3'; }
function tn_campus_accounts_path(): string { return tn_campus_dir() . '/accounts.json'; }
function tn_campus_config_path(): string { return tn_campus_dir() . '/config.json'; }
function tn_campus_log_path(): string { return TN_LOG . '/campus/monitor.log'; }
function tn_campus_watch(): string { return TN_FLASH . '/scripts/campus-watch.sh'; }

function tn_campus_py_ok(): bool { return is_file(tn_campus_py()); }

/** Run a python snippet with campus/ as cwd (so `import srun` resolves). */
function tn_campus_eval(string $code, int $timeout = 30): array
{
    $cmd = 'cd ' . escapeshellarg(tn_campus_dir()) . ' && ' . escapeshellarg(tn_campus_py()) . ' -c ' . escapeshellarg($code);
    return tn_cmd(['bash', '-c', $cmd], $timeout);
}

function tn_campus_config(): array
{
    $d = ['enabled' => false, 'interval' => 15, 'check_url' => 'http://www.gstatic.com/generate_204'];
    $j = tn_read_json(tn_campus_config_path());
    if (is_array($j)) {
        $d = array_merge($d, $j);
    }
    $d['enabled'] = (bool)$d['enabled'];
    $d['interval'] = max(5, min(300, (int)$d['interval']));
    return $d;
}

function tn_campus_config_save(array $c): bool
{
    $cur = tn_campus_config();
    $cur['enabled'] = !empty($c['enabled']);
    if (isset($c['interval'])) $cur['interval'] = max(5, min(300, (int)$c['interval']));
    if (isset($c['check_url']) && is_string($c['check_url']) && $c['check_url'] !== '') $cur['check_url'] = $c['check_url'];
    return tn_write_json(tn_campus_config_path(), $cur);
}

/** Accounts with secrets masked (pass_set only). */
function tn_campus_accounts_public(): array
{
    $j = tn_read_json(tn_campus_accounts_path());
    $out = [];
    foreach ((array)($j['accounts'] ?? []) as $a) {
        if (!is_array($a)) continue;
        $out[] = [
            'username' => (string)($a['username'] ?? ''),
            'remark' => (string)($a['remark'] ?? ''),
            'enabled' => (bool)($a['enabled'] ?? true),
            'pass_set' => !empty($a['password']),
        ];
    }
    return $out;
}

function tn_campus_daemon(): array
{
    [$rc, $out] = tn_cmd(['bash', tn_campus_watch(), 'status'], 10);
    $pid = 0;
    if (preg_match('/pid (\d+)/', $out, $m)) $pid = (int)$m[1];
    return ['running' => $rc === 0, 'pid' => $pid, 'message' => trim($out)];
}

/* -------------------- actions -------------------- */

function tn_action_campus_status(): array
{
    $usage = ['online' => false, 'error' => 'python 未安装'];
    if (tn_campus_py_ok()) {
        $code = "import srun,json\n"
            . "try:\n    d=srun.summarize_usage(srun.status())\nexcept Exception as e:\n    d={'online':False,'error':str(e)}\n"
            . "d['portal']=srun.portal_reachable()\nd['internet']=srun.internet_ok()\nprint(json.dumps(d))";
        [$rc, $out] = tn_campus_eval($code, 30);
        $j = json_decode(trim($out), true);
        if ($rc === 0 && is_array($j)) $usage = $j;
        else $usage = ['online' => false, 'error' => trim($out) ?: '查询失败'];
    }
    return [
        'usage' => $usage,
        'daemon' => tn_campus_daemon(),
        'config' => tn_campus_config(),
        'accounts' => tn_campus_accounts_public(),
        'py' => tn_campus_py_ok(),
        'script' => is_file(tn_campus_dir() . '/buct_auth.py'),
    ];
}

function tn_action_campus_login(): array
{
    if (!tn_campus_py_ok()) throw new RuntimeException('便携 python 未安装');
    [$rc, $out] = tn_cmd([tn_campus_py(), tn_campus_dir() . '/buct_auth.py', 'login'], 60);
    tn_audit('campus.login', [], $rc === 0);
    return ['ok' => $rc === 0, 'output' => trim($out)];
}

function tn_action_campus_logout(): array
{
    if (!tn_campus_py_ok()) throw new RuntimeException('便携 python 未安装');
    [$rc, $out] = tn_cmd([tn_campus_py(), tn_campus_dir() . '/buct_auth.py', 'logout'], 30);
    tn_audit('campus.logout', [], $rc === 0);
    return ['ok' => $rc === 0, 'output' => trim($out)];
}

function tn_action_campus_monitor(): array
{
    $op = (string)tn_param('op', 'status');
    if (!in_array($op, ['start', 'stop', 'restart'], true)) $op = 'status';
    if ($op !== 'status') {
        // keep config.enabled in sync with the daemon switch
        $cfg = tn_campus_config();
        $cfg['enabled'] = ($op !== 'stop');
        tn_campus_config_save($cfg);
    }
    [$rc, $out] = tn_cmd(['bash', tn_campus_watch(), $op], 20);
    tn_audit('campus.monitor', ['op' => $op], $rc === 0);
    return ['daemon' => tn_campus_daemon(), 'output' => trim($out)];
}

function tn_action_campus_accounts_save(): array
{
    $raw = (string)tn_param('accounts', '[]');
    $in = json_decode($raw, true);
    if (!is_array($in)) throw new RuntimeException('账号参数非法');
    $existing = [];
    $j = tn_read_json(tn_campus_accounts_path());
    foreach ((array)($j['accounts'] ?? []) as $a) {
        if (is_array($a) && !empty($a['username'])) $existing[(string)$a['username']] = $a;
    }
    $out = [];
    foreach ($in as $a) {
        if (!is_array($a) || empty($a['username'])) continue;
        $u = trim((string)$a['username']);
        $old = $existing[$u] ?? [];
        $pwd = (string)($a['password'] ?? '');
        if ($pwd === '') $pwd = (string)($old['password'] ?? '');  // 留空保留原密码
        if ($pwd === '') continue;  // 新账号必须给密码
        $out[] = [
            'username' => $u,
            'password' => $pwd,
            'remark' => trim((string)($a['remark'] ?? '')),
            'enabled' => !empty($a['enabled']),
        ];
    }
    if (!tn_write_json(tn_campus_accounts_path(), ['accounts' => $out])) {
        throw new RuntimeException('保存账号失败');
    }
    @chmod(tn_campus_accounts_path(), 0600);
    tn_audit('campus.accounts.save', ['count' => count($out)]);
    return ['accounts' => tn_campus_accounts_public()];
}

function tn_action_campus_config_save(): array
{
    $c = [];
    $en = tn_param('enabled', null);
    if ($en !== null) $c['enabled'] = ((string)$en === '1');
    $iv = tn_param('interval', null);
    if ($iv !== null) $c['interval'] = (int)$iv;
    $cu = tn_param('check_url', null);
    if ($cu !== null) $c['check_url'] = (string)$cu;
    if (!tn_campus_config_save($c)) throw new RuntimeException('保存配置失败');
    // apply daemon switch immediately
    if (isset($c['enabled'])) {
        tn_cmd(['bash', tn_campus_watch(), $c['enabled'] ? 'start' : 'stop'], 20);
    }
    tn_audit('campus.config.save', $c);
    return ['config' => tn_campus_config(), 'daemon' => tn_campus_daemon()];
}

function tn_action_campus_log(): array
{
    $path = tn_campus_log_path();
    if (!is_file($path)) return ['lines' => [], 'exists' => false];
    $lines = max(10, min(2000, (int)tn_param('lines', 200)));
    [$rc, $out] = tn_cmd(['tail', '-n', (string)$lines, $path], 15);
    return ['lines' => explode("\n", $out), 'exists' => true];
}