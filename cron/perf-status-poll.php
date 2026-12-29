<?php
/**
 * ELLSMS — how many delivery statuses can the status-worker check per minute?
 *
 * Seeds sent messages that wait for their delivery report, then runs the worker's own tick
 * (gateway_status_drain()) against the mock gateway, once as it used to work (one pass per interval)
 * and once with the current settings. The rate counts the sleep after each tick:
 *
 *   messages per minute = checked / (tick duration + interval) * 60
 *
 * MOCK ONLY, on a disposable database: it refuses a database whose name does not contain "test", and
 * one that has other messages waiting for a status (they would be polled too).
 *
 *   ELLSMS_TEST_DB_HOST=127.0.0.1 ELLSMS_TEST_DB_NAME=ellsms_test ... php cron/perf-status-poll.php
 *
 *   --pending=N    messages waiting                                       (default 20000)
 *   --latency=MS   the mock provider's answer time per request            (default 200)
 *   --ticks=N      ticks measured per scenario                            (default 2)
 *   --batch=N      SMS_GATEWAY_STATUS_BATCH of the «current» scenario     (default: the environment's)
 *   --passes=N     SMS_GATEWAY_STATUS_MAX_PASSES of it                    (default: the environment's)
 *   --interval=S   SMS_GATEWAY_STATUS_WORKER_INTERVAL_SECONDS             (default: the environment's)
 *   --json         print only the result as JSON
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$testHost = getenv('ELLSMS_TEST_DB_HOST');
if ($testHost === false || $testHost === '') {
    fwrite(STDERR, "REFUSING TO RUN: set ELLSMS_TEST_DB_HOST / _PORT / _NAME / _USER / _PASS to a disposable test database.\n");
    exit(1);
}
putenv('BACKEND_DB_HOST=' . $testHost);
foreach (['PORT' => '3306', 'NAME' => 'ellsms_test', 'USER' => 'ellsms_test', 'PASS' => 'ellsms_test'] as $key => $default) {
    putenv("BACKEND_DB_{$key}=" . (getenv("ELLSMS_TEST_DB_{$key}") ?: $default));
}
putenv('APP_ENV=testing');
require_once $root . '/app/backend.php';
Logger::setCliMirror(false);

if (!str_contains(strtolower((string)env('BACKEND_DB_NAME', '')), 'test')) {
    fwrite(STDERR, "REFUSING TO RUN: the database name does not contain \"test\".\n");
    exit(1);
}

$opts = getopt('', ['pending:', 'latency:', 'ticks:', 'batch:', 'passes:', 'interval:', 'json']);
$pending  = max(100, (int)($opts['pending'] ?? 20000));
$latency  = max(0, (int)($opts['latency'] ?? 200));
$ticks    = max(1, (int)($opts['ticks'] ?? 2));
$batch    = max(1, (int)($opts['batch'] ?? gateway_status_batch_size()));
$passes   = max(1, (int)($opts['passes'] ?? gateway_status_max_passes()));
$interval = max(5, (int)($opts['interval'] ?? env('SMS_GATEWAY_STATUS_WORKER_INTERVAL_SECONDS', '15')));

$db = db();
$waiting = (int)$db->query(
    "SELECT (SELECT COUNT(*) FROM ellsms_bulk_items WHERE status = 'sent' AND provider_message_id IS NOT NULL
               AND (delivery_status IS NULL OR delivery_status NOT IN (" . GATEWAY_TERMINAL_STORED_SQL . ")))
          + (SELECT COUNT(*) FROM ellsms_message_attempts WHERE status = 'accepted' AND provider_message_id IS NOT NULL
               AND (delivery_status IS NULL OR delivery_status NOT IN (" . GATEWAY_TERMINAL_STORED_SQL . ")))"
)->fetchColumn();
if ($waiting > 0) {
    fwrite(STDERR, "REFUSING TO RUN: {$waiting} other message(s) in this database wait for a delivery status.\n");
    exit(1);
}

$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
// Output to /dev/null: nobody reads a pipe here, and a full one would block the mock.
// The mock reads its settings from $_ENV, which php.ini's usual variables_order (GPCS) leaves empty.
$mock = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:' . $port, $root . '/mock/gateway.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root . '/mock',
    array_merge(getenv(), ['MOCK_SMS_MODE' => 'success', 'MOCK_SMS_LATENCY_MS' => (string)$latency, 'MOCK_SMS_REQUEST_LOG' => '/dev/null']));

$suffix = bin2hex(random_bytes(4));
$gatewayId = $userId = $jobId = 0;
$cleanup = static function () use ($db, $mock, &$gatewayId, &$userId, &$jobId): void {
    proc_terminate($mock);
    $db->prepare('DELETE FROM ellsms_bulk_items WHERE job_id = ?')->execute([$jobId]);
    $db->prepare('DELETE FROM ellsms_bulk_jobs WHERE id = ?')->execute([$jobId]);
    foreach (['ellsms_provider_response_audit', 'ellsms_sms_gateway_parameters', 'ellsms_sms_gateway_status_connectors', 'ellsms_sms_gateway_send_connectors'] as $table) {
        $db->prepare("DELETE FROM {$table} WHERE gateway_id = ?")->execute([$gatewayId]);
    }
    $db->prepare('DELETE FROM ellsms_sms_gateways WHERE id = ?')->execute([$gatewayId]);
    $db->prepare('DELETE FROM user_ WHERE id = ?')->execute([$userId]);
};

$results = [];
try {
    for ($i = 0; $i < 100 && !($c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2)); $i++) usleep(50000);
    if (empty($c)) throw new RuntimeException('the mock gateway did not start');
    fclose($c);

    $url = 'http://127.0.0.1:' . $port;
    $db->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?,1,0)')->execute(['perfst_' . $suffix]);
    $userId = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO ellsms_sms_gateways (code, name, status, send_mode, send_enabled, status_enabled, is_default, is_mock, config_version)
                  VALUES (?,?,'active','batch',1,1,0,1,1)")->execute(['perfst_' . $suffix, 'perf status']);
    $gatewayId = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO ellsms_sms_gateway_send_connectors (gateway_id, endpoint_url, success_rule_json) VALUES (?,?,?)')
       ->execute([$gatewayId, $url . '/send', json_encode(['http' => ['min' => 200, 'max' => 299], 'rules' => []])]);
    // Every answer is «sent» (not final) and the delay is an hour: each message is asked about once.
    $db->prepare("INSERT INTO ellsms_sms_gateway_status_connectors
                    (gateway_id, endpoint_url, http_method, content_type, tls_verify, auth_type, success_rule_json, response_mapping_json,
                     status_mapping_json, poll_initial_delay_seconds, poll_max_attempts, poll_max_age_seconds)
                  VALUES (?,?,'POST','application/json',0,'none',?,?,?,3600,0,172800)")
       ->execute([$gatewayId, $url . '/status',
           json_encode(['rules' => [['source' => 'body', 'path' => 'error_code', 'operator' => 'equals', 'values' => [0]]]]),
           json_encode(['provider_status' => 'state', 'items_path' => 'states', 'id_path' => 'id', 'status_path' => 'state']),
           json_encode(['1' => 'sent', '2' => 'sent', '3' => 'sent', '4' => 'sent', '5' => 'sent'])]);
    $db->prepare("INSERT INTO ellsms_sms_gateway_parameters
                    (gateway_id, connector, location, scope, scope_id, param_key, value_type, value, data_type, status, sort_order, active_slot)
                  VALUES (?,'status','body','gateway',NULL,'reference_ids','variable','provider_message_ids','integer_list','active',0,?)")
       ->execute([$gatewayId, "{$gatewayId}:status:body:gateway::reference_ids"]);
    $db->prepare("INSERT INTO ellsms_bulk_jobs (user_id, type, title, originator, status, total_rows) VALUES (?,'p2p','perf status','5000','done',?)")
       ->execute([$userId, $pending]);
    $jobId = (int)$db->lastInsertId();
    for ($done = 0; $done < $pending; $done += $n) {
        $n = min(2000, $pending - $done);
        $rows = [];
        for ($i = 1; $i <= $n; $i++) {
            $k = $done + $i;
            $rows[] = "({$jobId},'98912" . str_pad((string)$k, 7, '0', STR_PAD_LEFT) . "','x','sent',{$gatewayId},1,'" . (7000000000 + $k) . "','sent',NOW() - INTERVAL 2 HOUR)";
        }
        $db->exec('INSERT INTO ellsms_bulk_items (job_id, mobile, content, status, gateway_id, gateway_config_version, provider_message_id, delivery_status, created_at) VALUES ' . implode(',', $rows));
    }
    gateway_cache_reset();

    foreach (['before' => [100, 1], 'current' => [$batch, $passes]] as $scenario => [$b, $p]) {
        $db->prepare('UPDATE ellsms_bulk_items SET delivery_checked_at = NULL, delivery_attempts = 0 WHERE job_id = ?')->execute([$jobId]);
        putenv('SMS_GATEWAY_STATUS_BATCH=' . $b);
        $checked = $failed = $requests = $ran = 0;
        $busy = 0.0;
        for ($t = 0; $t < $ticks; $t++) {
            $start = microtime(true);
            $stats = gateway_status_drain($p, (float)$interval);
            $busy += microtime(true) - $start;
            $checked += $stats['polled'] ?? 0;
            $failed += $stats['failed'] ?? 0;
            $requests += $stats['requests'] ?? 0;
            $ran += $stats['passes'];
        }
        if ($busy * 1000 < $requests * $latency) throw new RuntimeException("{$scenario}: the mock did not apply its latency");
        if ($failed > 0 || $checked === 0) throw new RuntimeException("{$scenario}: {$failed} failed, {$checked} checked - the numbers would mean nothing");
        $perMinute = $checked / ($busy + $ticks * $interval) * 60;
        $results[$scenario] = [
            'batch' => $b, 'max_passes' => $p, 'passes_run' => $ran, 'checked' => $checked, 'requests' => $requests,
            'tick_seconds' => round($busy / $ticks, 2), 'per_minute' => (int)round($perMinute),
            'minutes_for_100k' => round(100000 / $perMinute, 1),
            'queue_emptied' => $checked >= $pending, // then the rate is limited by --pending: use a larger one
        ];
    }
} catch (Throwable $t) {
    fwrite(STDERR, 'FAILED: ' . $t->getMessage() . "\n");
    $cleanup();
    exit(1);
}
$cleanup();

$out = ['pending' => $pending, 'latency_ms' => $latency, 'interval_seconds' => $interval, 'request_max' => gateway_status_request_max()] + $results;
if (isset($opts['json'])) {
    echo json_encode($out, JSON_PRETTY_PRINT), "\n";
    exit(0);
}
echo "Delivery-status polling: {$pending} waiting, provider answers in {$latency} ms, {$out['request_max']} ids per request, {$interval} s interval\n\n";
printf("%-9s %6s %7s %9s %9s %12s %14s\n", '', 'batch', 'passes', 'checked', 'tick (s)', 'per minute', '100k takes');
foreach ($results as $name => $r) {
    printf("%-9s %6d %7d %9d %9.2f %12s %11.1f min%s\n", $name, $r['batch'], $r['max_passes'], $r['checked'], $r['tick_seconds'],
        number_format($r['per_minute']), $r['minutes_for_100k'], $r['queue_emptied'] ? '  (queue emptied: raise --pending)' : '');
}
