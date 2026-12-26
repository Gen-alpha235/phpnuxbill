<?php
/**
 * THENASHARA Home WiFi — disconnect worker.
 *
 * Consumes the queue written by homewifi_router_command()
 * ($CACHE_PATH/homewifi_disconnect.jsonl) and turns each line into a
 * RouterOS hotspot kick. Runs out of band (cron every minute or a daemon),
 * never inside the payment webhook.
 *
 * Modes:
 *   --mode=mock   parse + dedupe + audit only (default, safe everywhere)
 *   --mode=ssh    execute over SSH: ssh user@router "/ip/hotspot/active/remove [find mac-address=...]"
 *                 requires key-based SSH to the router; needs sshpass only if you
 *                 pass a password, which this tool deliberately does not store.
 *
 * Usage:
 *   php homewifi/bin/disconnect_worker.php --file=/path/homewifi_disconnect.jsonl \
 *        --state=/path/homewifi_disconnect.state.json --mode=mock
 */

$opts = getopt('', ['file::', 'state::', 'mode::', 'audit::', 'host::', 'user::', 'dry-run']);
$file = $opts['file'] ?? (getenv('HW_OUTBOX') ?: (getenv('CACHE_PATH') ? getenv('CACHE_PATH') . '/homewifi_disconnect.jsonl' : '/tmp/homewifi_disconnect.jsonl'));
$stateFile = $opts['state'] ?? ($file . '.state.json');
$auditFile = $opts['audit'] ?? ($file . '.audit.jsonl');
$mode = $opts['mode'] ?? 'mock';
$host = $opts['host'] ?? '';
$user = $opts['user'] ?? '';

if (!file_exists($file)) {
    fwrite(STDERR, "no outbox at $file\n");
    exit(0); // nothing queued is a normal state
}

$state = ['offset' => 0, 'seen' => []];
if (file_exists($stateFile)) {
    $decoded = json_decode((string)file_get_contents($stateFile), true);
    if (is_array($decoded)) {
        $state = $decoded + $state;
    }
}

$size = filesize($file);
if ($size === (int)$state['offset']) {
    echo "up to date: 0 new commands\n";
    exit(0);
}

$fh = fopen($file, 'rb');
fseek($fh, (int)$state['offset']);

$done = 0;
$skipped = 0;
$failed = 0;

while (($line = fgets($fh)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $cmd = json_decode($line, true);
    if (!is_array($cmd) || ($cmd['action'] ?? '') !== 'disconnect' || empty($cmd['mac'])) {
        $skipped++;
        continue;
    }
    $key = strtoupper((string)$cmd['mac']) . '@' . (int)($cmd['ts'] ?? 0);
    if (isset($state['seen'][$key])) {
        $skipped++;
        continue;
    }

    $rosCommand = '/ip/hotspot/active/remove [find mac-address="' . strtoupper((string)$cmd['mac']) . '"]';
    $okFlag = true;
    $error = null;

    if ($mode === 'ssh') {
        if ($host === '' || $user === '') {
            $okFlag = false;
            $error = 'ssh mode needs --host and --user';
        } else {
            $cmdline = 'ssh -o BatchMode=yes -o ConnectTimeout=8 '
                . escapeshellarg($user . '@' . $host) . ' ' . escapeshellarg($rosCommand);
            exec($cmdline . ' 2>&1', $out, $rc);
            $okFlag = ($rc === 0);
            $error = $okFlag ? null : implode(' | ', array_slice($out, 0, 3));
        }
    } else {
        // mock: no device exists here, record what would be sent
        $error = null;
    }

    $record = [
        'ts' => time(),
        'mode' => $mode,
        'mac' => strtoupper((string)$cmd['mac']),
        'order_ref' => (string)($cmd['order_ref'] ?? ''),
        'queued_at' => (int)($cmd['ts'] ?? 0),
        'command' => $rosCommand,
        'result' => $okFlag ? 'ok' : 'failed',
        'error' => $error,
    ];
    file_put_contents($auditFile, json_encode($record, JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND);
    if ($okFlag) {
        $done++;
        $state['seen'][$key] = time();
    } else {
        $failed++;
    }
}

$state['offset'] = $size;
// keep the dedupe map bounded: last 5000 entries
$state['seen'] = array_slice($state['seen'], -5000, null, true);
file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_SLASHES));

echo "mode=$mode executed=$done skipped=$skipped failed=$failed\n";
exit($failed > 0 ? 2 : 0);
