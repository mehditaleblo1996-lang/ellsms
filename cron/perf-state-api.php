<?php
/**
 * ELLSMS — how fast does GET /api/v1/messages/{id}/state answer on this server?
 *
 * Takes the newest message ids of the API key's own organization from the database and asks the public
 * API for the state of each. It only reads: no message is sent and no row is changed (the requests are
 * counted in the API traffic statistics like any other). Meant for production, so it starts gently.
 *
 *   read -rsp 'API key: ' ELLSMS_API_KEY; export ELLSMS_API_KEY
 *   docker compose exec -T -e ELLSMS_API_KEY app php cron/perf-state-api.php
 *
 *   --count=N         requests                                             (default 5000, at most 50000)
 *   --concurrency=N   requests in flight at once                           (default 10, at most 50)
 *   --url=URL         site to ask, e.g. the public https:// address        (default http://127.0.0.1, this container)
 *
 * The key is read from the environment only, never from an argument (arguments show in the process list).
 */

declare(strict_types=1);

// Also runs from standard input (php -- < file) inside a container that does not have this file yet.
$root = is_file(__DIR__ . '/../app/bootstrap.php') ? dirname(__DIR__) : (string)getcwd();
require_once $root . '/app/bootstrap.php';
Logger::setCliMirror(false);

function perf_state_fail(string $message): never {
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$options = ['count' => '5000', 'concurrency' => '10', 'url' => 'http://127.0.0.1'];
foreach (array_slice($argv, 1) as $argument) {
    if (!preg_match('/^--(count|concurrency|url)=(.+)$/', $argument, $m)) perf_state_fail("Unknown argument: {$argument}");
    $options[$m[1]] = $m[2];
}
$count = max(1, min(50000, (int)$options['count']));
$concurrency = max(1, min(50, (int)$options['concurrency']));
$url = rtrim($options['url'], '/');
if (!preg_match('#^https?://[^/]+$#', $url)) perf_state_fail('--url must look like https://example.com');

$rawKey = trim((string)getenv('ELLSMS_API_KEY'));
$parsed = $rawKey === '' ? null : api_key_parse($rawKey);
if ($parsed === null) perf_state_fail('Set ELLSMS_API_KEY to a complete API key.');

$t = microtime(true);
$db = db();
$connectMs = (microtime(true) - $t) * 1000;
$t = microtime(true);
$db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true); // one round trip each
for ($i = 0; $i < 10; $i++) $db->query('SELECT 1')->fetchColumn();
$pingMs = (microtime(true) - $t) * 100;

$st = $db->prepare('SELECT organization_id FROM ellsms_api_keys WHERE key_prefix = ?');
$st->execute([$parsed['prefix']]);
$organizationId = (int)$st->fetchColumn();
if ($organizationId <= 0) perf_state_fail('This API key does not exist here.');

$st = $db->prepare("SELECT public_id FROM ellsms_api_messages WHERE organization_id = ? AND public_id IS NOT NULL ORDER BY created_at DESC LIMIT {$count}");
$st->execute([$organizationId]);
$ids = $st->fetchAll(PDO::FETCH_COLUMN);
if ($ids === []) perf_state_fail('The organization of this key has not sent any message through POST /api/v1/messages.');

$ask = static function (array $urls, int $concurrency, array $headers): array {
    $multi = curl_multi_init();
    $times = [];
    $codes = [];
    $next = 0;
    $total = count($urls);
    $add = static function () use (&$next, $urls, $total, $headers, $multi): void {
        if ($next >= $total) return;
        $ch = curl_init($urls[$next++]);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
        curl_multi_add_handle($multi, $ch);
    };
    for ($i = 0; $i < $concurrency; $i++) $add();
    do {
        curl_multi_exec($multi, $running);
        while ($done = curl_multi_info_read($multi)) {
            $ch = $done['handle'];
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $codes[$code] = ($codes[$code] ?? 0) + 1;
            $times[] = curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000;
            curl_multi_remove_handle($multi, $ch);
            $add();
            $running = 1;
        }
        if ($running) curl_multi_select($multi, 0.05);
    } while ($running);
    sort($times);
    ksort($codes);
    return [$times, $codes];
};
$at = static fn(array $times, float $part): float => $times[(int)floor((count($times) - 1) * $part)];
$row = static function (string $name, array $times) use ($at): void {
    printf("%-26s %8.1f %8.1f %8.1f %8.1f ms\n", $name, $at($times, 0.5), $at($times, 0.95), $at($times, 0.99), $at($times, 1.0));
};
$headers = ['Authorization: Bearer ' . $rawKey, 'Accept: application/json'];
$urls = [];
for ($i = 0; $i < $count; $i++) $urls[] = $url . '/api/v1/messages/' . $ids[$i % count($ids)] . '/state';

[$first, $firstCodes] = $ask(array_slice($urls, 0, 1), 1, $headers);
if (!isset($firstCodes[200])) perf_state_fail('The first request answered ' . array_key_first($firstCodes) . ' instead of 200; stopped. (401: key revoked; 403: IP allowlist, scope or menu; 0: no connection)');

printf("%s, %d requests, %d different messages, %d at once\n", $url, $count, count($ids), $concurrency);
printf("database: connect %.1f ms, one query %.1f ms\n", $connectMs, $pingMs);
$sessions = @scandir((string)ini_get('session.save_path'));
if ($sessions !== false) printf("session files: %d\n", max(0, count($sessions) - 2));
printf("\n%-26s %8s %8s %8s %8s\n", '', 'median', '95%', '99%', 'slowest');
[$times] = $ask(array_fill(0, 50, $url . '/health'), 1, []);
$row('/health, one by one', $times);
[$times] = $ask(array_slice($urls, 0, min(100, $count)), 1, $headers);
$row('state, one by one', $times);
$t = microtime(true);
[$times, $codes] = $ask($urls, $concurrency, $headers);
$seconds = microtime(true) - $t;
$row("state, {$concurrency} at once", $times);
printf("\n%.0f requests/s, %.1f s in total\n", $count / $seconds, $seconds);
foreach ($codes as $code => $n) printf("HTTP %d: %d\n", $code, $n);
exit(array_keys($codes) === [200] ? 0 : 2);
