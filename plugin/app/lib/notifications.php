<?php
/** Unraid notification center (read + archive). */
declare(strict_types=1);

function tn_parse_notify_file(string $path): ?array
{
    $data = @parse_ini_file($path, false, INI_SCANNER_RAW);
    if (!is_array($data)) {
        return null;
    }
    return [
        'file' => basename($path),
        'timestamp' => (int)($data['timestamp'] ?? 0),
        'event' => (string)($data['event'] ?? ''),
        'subject' => (string)($data['subject'] ?? ''),
        'description' => (string)($data['description'] ?? ''),
        'importance' => (string)($data['importance'] ?? 'normal'),
        'link' => (string)($data['link'] ?? ''),
        'message' => (string)($data['message'] ?? ''),
    ];
}

function tn_notifications(): array
{
    [$rc, $out] = tn_cmd(['/usr/local/emhttp/webGui/scripts/notify', 'get'], 10);
    $unread = [];
    if ($rc === 0) {
        $j = json_decode($out, true);
        if (is_array($j)) {
            foreach ($j as $n) {
                if (!is_array($n)) {
                    continue;
                }
                $unread[] = [
                    'file' => (string)($n['file'] ?? ''),
                    'timestamp' => (int)($n['timestamp'] ?? 0),
                    'event' => (string)($n['event'] ?? ''),
                    'subject' => (string)($n['subject'] ?? ''),
                    'description' => (string)($n['description'] ?? ''),
                    'importance' => (string)($n['importance'] ?? 'normal'),
                    'link' => (string)($n['link'] ?? ''),
                    'message' => (string)($n['message'] ?? ''),
                ];
            }
        }
    }
    if (!$unread) {
        foreach (glob('/tmp/notifications/unread/*.notify') ?: [] as $f) {
            $n = tn_parse_notify_file($f);
            if ($n) {
                $unread[] = $n;
            }
        }
    }

    $archive = [];
    $files = glob('/tmp/notifications/archive/*.notify') ?: [];
    usort($files, fn($a, $b) => @filemtime($b) <=> @filemtime($a));
    foreach (array_slice($files, 0, 60) as $f) {
        $n = tn_parse_notify_file($f);
        if ($n) {
            $archive[] = $n;
        }
    }
    usort($unread, fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);

    return [
        'unread' => $unread,
        'archive' => $archive,
        'count' => count($unread),
        'alert_count' => count(array_filter($unread, fn($n) => $n['importance'] === 'alert')),
    ];
}

function tn_notification_archive(string $file): bool
{
    if (!preg_match('/^[A-Za-z0-9_.-]+\.notify$/', $file)) {
        tn_fail(400, 'bad_file', '通知文件名非法');
    }
    [$rc, $out] = tn_cmd(['/usr/local/emhttp/webGui/scripts/notify', 'archive', $file], 10);
    tn_audit('notifications.archive', ['file' => $file], $rc === 0, $out);
    return $rc === 0;
}
