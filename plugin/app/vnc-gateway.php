#!/usr/bin/env php
<?php
/**
 * TankNAS VNC gateway.
 *
 * A tiny WebSocket <-> TCP relay for the browser VNC client (noVNC).
 * It listens on 127.0.0.1 only; nginx exposes it to authenticated Unraid
 * sessions through the stock /wsproxy/<port>/ location:
 *
 *   browser --> https://nas/wsproxy/6080/websockify/<token> --> this process
 *           --> <device vnc_host>:<vnc_port>
 *
 * The token comes from devices.json and can only target a registered device,
 * so this is not an open TCP proxy. The VNC server's own password still
 * applies on top.
 */
declare(strict_types=1);

const TN_GW_WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
const TN_GW_MAX_FRAME = 1048576;

$DEVICES_FILE = '/boot/config/plugins/tanknas/devices.json';
$LOG_FILE = '/var/log/tanknas/vnc-gateway.log';
$BIND = '127.0.0.1';
$PORT = 6080;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--port=')) {
        $PORT = (int)substr($arg, 7);
    } elseif (str_starts_with($arg, '--bind=')) {
        $BIND = substr($arg, 7);
    } elseif (str_starts_with($arg, '--devices=')) {
        $DEVICES_FILE = substr($arg, 10);
    } elseif (str_starts_with($arg, '--log=')) {
        $LOG_FILE = substr($arg, 6);
    }
}
$PORT = max(1024, min(65535, $PORT));
if (!in_array($BIND, ['127.0.0.1', '::1', 'localhost'], true)) {
    fwrite(STDERR, "refusing non-loopback bind: {$BIND}\n");
    exit(1);
}

@mkdir(dirname($LOG_FILE), 0777, true);

function tn_gw_log(string $msg): void
{
    global $LOG_FILE;
    @file_put_contents($LOG_FILE, date('c') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function tn_gw_http($sock, int $status, string $body, string $ctype = 'text/plain; charset=utf-8'): void
{
    $reasons = [
        200 => 'OK',
        400 => 'Bad Request',
        403 => 'Forbidden',
        404 => 'Not Found',
        426 => 'Upgrade Required',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
    ];
    $reason = $reasons[$status] ?? 'Error';
    $msg = "HTTP/1.1 {$status} {$reason}\r\n"
        . "Content-Type: {$ctype}\r\n"
        . 'Content-Length: ' . strlen($body) . "\r\n"
        . "Connection: close\r\n"
        . "Cache-Control: no-store\r\n"
        . "X-Content-Type-Options: nosniff\r\n\r\n"
        . $body;
    @fwrite($sock, $msg);
}

function tn_gw_devices(string $file): array
{
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !is_array($data['items'] ?? null)) {
        return [];
    }
    return array_values(array_filter($data['items'], 'is_array'));
}

function tn_gw_find_device(array $items, string $token): ?array
{
    foreach ($items as $d) {
        $t = strtolower((string)($d['vnc_token'] ?? ''));
        if ($t !== '' && hash_equals($t, $token)) {
            return $d;
        }
    }
    return null;
}

/** Read an HTTP request head. Returns the raw bytes (headers + any extra). */
function tn_gw_read_request($sock): string
{
    stream_set_blocking($sock, true);
    stream_set_timeout($sock, 5);
    $buf = '';
    while (strlen($buf) < 32768) {
        $chunk = @fread($sock, 4096);
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($sock);
            if (!empty($meta['timed_out']) || feof($sock)) {
                break;
            }
            continue;
        }
        $buf .= $chunk;
        if (strpos($buf, "\r\n\r\n") !== false) {
            break;
        }
    }
    return $buf;
}

/** @return array{0:string,1:array<string,string>,2:string} [request line, headers, extra bytes] */
function tn_gw_parse_headers(string $raw): array
{
    $eoh = strpos($raw, "\r\n\r\n");
    if ($eoh === false) {
        return ['', [], ''];
    }
    $head = substr($raw, 0, $eoh);
    $extra = substr($raw, $eoh + 4);
    $lines = explode("\r\n", $head);
    $requestLine = (string)array_shift($lines);
    $headers = [];
    foreach ($lines as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
    }
    return [$requestLine, $headers, $extra];
}

function tn_ws_frame(string $payload, int $opcode = 0x2): string
{
    $len = strlen($payload);
    $head = chr(0x80 | ($opcode & 0x0f));
    if ($len < 126) {
        $head .= chr($len);
    } elseif ($len <= 0xffff) {
        $head .= chr(126) . pack('n', $len);
    } else {
        $head .= chr(127) . pack('J', $len);
    }
    return $head . $payload;
}

/**
 * Extract one complete frame from $buf.
 * Returns null when more bytes are needed, false on a protocol error.
 */
function tn_ws_parse(string &$buf)
{
    $len = strlen($buf);
    if ($len < 2) {
        return null;
    }
    $b1 = ord($buf[0]);
    $b2 = ord($buf[1]);
    $fin = ($b1 & 0x80) !== 0;
    $opcode = $b1 & 0x0f;
    $masked = ($b2 & 0x80) !== 0;
    $plen = $b2 & 0x7f;
    $off = 2;
    if ($plen === 126) {
        if ($len < 4) {
            return null;
        }
        $u = unpack('n', substr($buf, 2, 2));
        $plen = (int)($u[1] ?? 0);
        $off = 4;
    } elseif ($plen === 127) {
        if ($len < 10) {
            return null;
        }
        $u = unpack('J', substr($buf, 2, 8));
        $plen = (int)($u[1] ?? 0);
        $off = 10;
    }
    if ($plen < 0 || $plen > TN_GW_MAX_FRAME) {
        return false;
    }
    if (!$masked) {
        return false;
    }
    if ($len < $off + 4 + $plen) {
        return null;
    }
    $mask = substr($buf, $off, 4);
    $payload = substr($buf, $off + 4, $plen);
    $buf = substr($buf, $off + 4 + $plen);
    if ($plen > 0) {
        $key = str_repeat($mask, (int)ceil($plen / 4));
        $payload = $payload ^ substr($key, 0, $plen);
    }
    return ['fin' => $fin, 'opcode' => $opcode, 'payload' => $payload];
}

function tn_gw_relay($client, $vnc, string $deviceLabel, string $initial = ''): void
{
    stream_set_blocking($client, false);
    stream_set_blocking($vnc, false);
    $clientBuf = $initial;
    $toVnc = '';
    $toClient = '';
    $last = time();
    $closed = false;

    while (!$closed) {
        $read = [$client, $vnc];
        $write = [];
        $wantVnc = $toVnc !== '';
        $wantClient = $toClient !== '';
        if ($wantVnc) {
            $write[] = $vnc;
        }
        if ($wantClient) {
            $write[] = $client;
        }
        $except = null;
        $n = @stream_select($read, $write, $except, 1);
        if ($n === false) {
            break;
        }

        if (in_array($client, $read, true)) {
            $data = @fread($client, 65536);
            if ($data === false || ($data === '' && feof($client))) {
                break;
            }
            if ($data !== '') {
                $clientBuf .= $data;
                $last = time();
            }
            while (true) {
                $frame = tn_ws_parse($clientBuf);
                if ($frame === null) {
                    break;
                }
                if ($frame === false) {
                    $closed = true;
                    break;
                }
                $op = (int)$frame['opcode'];
                if ($op === 0x8) {
                    $toClient .= tn_ws_frame('', 0x8);
                    $closed = true;
                    break;
                }
                if ($op === 0x9) {
                    $toClient .= tn_ws_frame((string)$frame['payload'], 0xA);
                } elseif ($op === 0xA) {
                    // pong: nothing to do
                } else {
                    $toVnc .= (string)$frame['payload'];
                }
            }
            if (strlen($clientBuf) > 4 * 1024 * 1024) {
                break;
            }
        }

        if (!$closed && in_array($vnc, $read, true)) {
            $data = @fread($vnc, 65536);
            if ($data === false || ($data === '' && feof($vnc))) {
                break;
            }
            if ($data !== '') {
                $toClient .= tn_ws_frame($data, 0x2);
                $last = time();
            }
        }

        if ($wantVnc && $toVnc !== '') {
            $w = @fwrite($vnc, $toVnc);
            if ($w === false) {
                break;
            }
            if ($w > 0) {
                $toVnc = substr($toVnc, $w);
            }
        }
        if ($wantClient && $toClient !== '') {
            $w = @fwrite($client, $toClient);
            if ($w === false) {
                break;
            }
            if ($w > 0) {
                $toClient = substr($toClient, $w);
            }
        }

        if (strlen($toClient) > 8 * 1024 * 1024) {
            break;
        }
        if (time() - $last > 7200) {
            break;
        }
    }

    @fwrite($client, tn_ws_frame('', 0x8));
    @fclose($vnc);
    @fclose($client);
    tn_gw_log('disconnected ' . $deviceLabel);
}

function tn_gw_handle($client): void
{
    global $DEVICES_FILE;
    $raw = tn_gw_read_request($client);
    if ($raw === '') {
        @fclose($client);
        return;
    }
    [$requestLine, $headers, $extra] = tn_gw_parse_headers($raw);
    if (!preg_match('#^GET\s+(\S+)\s+HTTP/1\.[01]$#i', $requestLine, $m)) {
        tn_gw_http($client, 400, "bad request\n");
        @fclose($client);
        return;
    }
    $target = $m[1];
    $path = (string)(parse_url($target, PHP_URL_PATH) ?: '');
    parse_str((string)(parse_url($target, PHP_URL_QUERY) ?: ''), $query);

    if ($path === '/health') {
        $items = tn_gw_devices($DEVICES_FILE);
        $body = json_encode(['ok' => true, 'service' => 'tanknas-vnc', 'devices' => count($items), 'time' => date('c')], JSON_UNESCAPED_SLASHES);
        tn_gw_http($client, 200, (string)$body, 'application/json; charset=utf-8');
        @fclose($client);
        return;
    }
    if ($path === '/' || $path === '/vnc') {
        tn_gw_http($client, 200, "TankNAS VNC gateway\nWebSocket endpoint: /websockify/<token>\n");
        @fclose($client);
        return;
    }

    $token = '';
    if (preg_match('#^/websockify/([a-f0-9]{24,64})$#', $path, $tm)) {
        $token = $tm[1];
    } elseif (isset($query['token']) && preg_match('/^[a-f0-9]{24,64}$/', (string)$query['token'])) {
        $token = (string)$query['token'];
    }
    if ($token === '') {
        tn_gw_http($client, 404, "unknown gateway path\n");
        @fclose($client);
        return;
    }

    $origin = (string)($headers['origin'] ?? '');
    if ($origin !== '') {
        $originHost = (string)(parse_url($origin, PHP_URL_HOST) ?: '');
        $requestHost = preg_replace('/:\d+$/', '', (string)($headers['host'] ?? ''));
        if ($originHost === '' || strcasecmp($originHost, $requestHost) !== 0) {
            tn_gw_log('rejected cross-origin websocket from ' . $origin);
            tn_gw_http($client, 403, "cross-origin websocket rejected\n");
            @fclose($client);
            return;
        }
    }

    $upgrade = strtolower((string)($headers['upgrade'] ?? ''));
    $key = (string)($headers['sec-websocket-key'] ?? '');
    $version = (string)($headers['sec-websocket-version'] ?? '');
    if ($upgrade !== 'websocket' || $key === '') {
        tn_gw_http($client, 400, "websocket upgrade required\n");
        @fclose($client);
        return;
    }
    if ($version !== '' && $version !== '13') {
        tn_gw_http($client, 426, "unsupported websocket version\n");
        @fclose($client);
        return;
    }

    $items = tn_gw_devices($DEVICES_FILE);
    $device = tn_gw_find_device($items, $token);
    if ($device === null || empty($device['vnc_enabled'])) {
        tn_gw_log('rejected token ' . substr($token, 0, 8) . '…');
        tn_gw_http($client, 403, "device not allowed\n");
        @fclose($client);
        return;
    }

    $host = trim((string)($device['vnc_host'] ?? '')) ?: (string)($device['ip'] ?? '');
    $port = (int)($device['vnc_port'] ?? 5900);
    if ($host === '' || $port < 1 || $port > 65535) {
        tn_gw_http($client, 500, "device has no valid VNC endpoint\n");
        @fclose($client);
        return;
    }

    $vnc = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 5);
    if (!$vnc) {
        tn_gw_log("connect failed {$host}:{$port} ({$errno} {$errstr})");
        tn_gw_http($client, 502, "cannot reach VNC server {$host}:{$port}\n");
        @fclose($client);
        return;
    }

    $accept = base64_encode(sha1($key . TN_GW_WS_GUID, true));
    $response = "HTTP/1.1 101 Switching Protocols\r\n"
        . "Upgrade: websocket\r\n"
        . "Connection: Upgrade\r\n"
        . "Sec-WebSocket-Accept: {$accept}\r\n\r\n";
    if (@fwrite($client, $response) === false) {
        @fclose($vnc);
        @fclose($client);
        return;
    }
    tn_gw_log("connected {$device['name']} ({$host}:{$port}) token=" . substr($token, 0, 8) . '…');
    tn_gw_relay($client, $vnc, (string)$device['name'] . ' (' . $host . ':' . $port . ')', $extra);
}

$server = @stream_socket_server("tcp://{$BIND}:{$PORT}", $errno, $errstr);
if (!$server) {
    tn_gw_log("cannot listen on {$BIND}:{$PORT}: {$errno} {$errstr}");
    fwrite(STDERR, "cannot listen on {$BIND}:{$PORT}: {$errno} {$errstr}\n");
    exit(1);
}
stream_set_blocking($server, true);
tn_gw_log("gateway listening on {$BIND}:{$PORT} (devices: {$DEVICES_FILE})");
echo date('c') . " VNC gateway listening on {$BIND}:{$PORT}\n";

$running = true;
$children = [];
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) {
        pcntl_signal($sig, static function () use (&$running): void {
            $running = false;
        });
    }
}

while ($running) {
    while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
        unset($children[$pid]);
    }
    $client = @stream_socket_accept($server, 1);
    if (!$client) {
        continue;
    }
    if (count($children) >= 8) {
        tn_gw_http($client, 503, "too many VNC sessions\n");
        @fclose($client);
        continue;
    }
    $pid = pcntl_fork();
    if ($pid === -1) {
        tn_gw_http($client, 503, "fork failed\n");
        @fclose($client);
        continue;
    }
    if ($pid === 0) {
        @fclose($server);
        try {
            tn_gw_handle($client);
        } catch (Throwable $e) {
            tn_gw_log('handler error: ' . $e->getMessage());
            @fclose($client);
        }
        exit(0);
    }
    $children[$pid] = true;
    @fclose($client);
}

foreach (array_keys($children) as $pid) {
    @posix_kill($pid, SIGTERM);
}
@fclose($server);
tn_gw_log('gateway stopped');
echo date('c') . " VNC gateway stopped\n";
