#!/usr/bin/env php
<?php
/**
 * TankNAS device watcher.
 *
 * Periodically probes every registered LAN device, keeps last_seen/online
 * state in /var/tmp/tanknas/devices/state.json and auto-wakes offline devices
 * that have "auto_wake" enabled. Started by scripts/devices-watch.sh.
 */
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/devices.php';

$once = in_array('--once', $argv, true);
$interval = (int)(tn_config()['devices']['watch_interval'] ?? 20);
$interval = max(5, min(300, $interval));
$stop = false;

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) {
        pcntl_signal($sig, static function () use (&$stop): void {
            $stop = true;
        });
    }
}

echo date('c') . " device watcher started (interval {$interval}s, once=" . ($once ? 'yes' : 'no') . ")\n";

do {
    $started = microtime(true);
    try {
        $res = tn_devices_check_all(true);
        $count = (int)($res['checked'] ?? 0);
        if ($once) {
            echo date('c') . " checked {$count} device(s)" . (!empty($res['busy']) ? ' (busy)' : '') . "\n";
        }
    } catch (Throwable $e) {
        tn_devices_log('watcher error: ' . $e->getMessage());
        fwrite(STDERR, date('c') . ' watcher error: ' . $e->getMessage() . "\n");
    }
    if ($once || $stop) {
        break;
    }
    $elapsed = microtime(true) - $started;
    $sleep = (int)floor($interval - $elapsed);
    if ($sleep < 1) {
        $sleep = 1;
    }
    sleep($sleep);
} while (!$stop);

echo date('c') . " device watcher stopped\n";
