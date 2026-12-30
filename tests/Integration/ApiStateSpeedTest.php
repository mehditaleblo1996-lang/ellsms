<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/Api/CounterBuffer.php';

/**
 * GET /messages/{id}/state over HTTP: customers poll it once per message, so it has a budget of database
 * round trips (docs/public-api.md «Speed»). Also that what was merged or buffered to get there still
 * holds: access is checked anew on every request and every request is counted.
 */
final class ApiStateSpeedTest extends TestCase
{
    private const MAX_QUERIES = 5;

    /** @var resource|null */
    private $server = null;
    private int $port;
    private string $tmp;
    private int $userId;
    private int $orgId;
    private int $keyId;
    private string $rawKey;
    private string $publicId;
    private int $attemptId;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $db = \db();
        $db->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?, 1, 0)')->execute(['speed_' . bin2hex(random_bytes(4))]);
        $this->userId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?, 1, 0, '')")->execute([$this->userId]);
        $this->orgId = (int)create_organization($this->userId, 'State speed')['organization_id'];
        $this->rawKey = api_key_create($this->orgId, $this->userId, 'k', [\ApiScopes::MESSAGES_READ])['raw_key'];
        $this->keyId = (int)$db->query("SELECT id FROM ellsms_api_keys WHERE organization_id = {$this->orgId}")->fetchColumn();
        $this->publicId = api_message_new_public_id();
        $db->prepare("INSERT INTO ellsms_api_messages (public_id, organization_id, api_key_id, user_id, originator, destinations_json, content, status) VALUES (?, ?, ?, ?, '5000', '[\"989121112233\"]', 'x', 'sent')")
            ->execute([$this->publicId, $this->orgId, $this->keyId, $this->userId]);
        $messageId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO ellsms_message_attempts (organization_id, user_id, reference_type, reference_id, error_code, status, destination, originator, content, delivery_status)
                      VALUES (?, ?, 'direct_send', ?, '', 'accepted', '989121112233', '5000', 'x', 'delivered')")->execute([$this->orgId, $this->userId, bin2hex(random_bytes(6))]);
        $this->attemptId = (int)$db->lastInsertId();
        api_message_link_attempts($messageId, [$this->attemptId]);
        message_public_id('attempt', $this->attemptId); // the id key exists from here on

        $this->tmp = sys_get_temp_dir() . '/state-speed-' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
        $this->port = 20100 + random_int(0, 800);
        $env = ['APP_ENV' => 'testing', 'API_ENABLED' => '1', 'API_RATE_LIMIT_MODE' => 'alert', 'TMPDIR' => $this->tmp];
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASS'] as $k) $env['BACKEND_DB_' . $k] = (string)getenv('BACKEND_DB_' . $k);
        // As docker/Dockerfile runs it: AuditPrepend.php before every script (after whatever the host already prepends).
        $prepend = "<?php\n" . (ini_get('auto_prepend_file') ? 'require ' . var_export((string)ini_get('auto_prepend_file'), true) . ";\n" : '')
            . 'require ' . var_export(dirname(__DIR__, 2) . '/app/Support/AuditPrepend.php', true) . ";\n";
        file_put_contents($this->tmp . '/prepend.php', $prepend);
        mkdir($this->tmp . '/sessions');
        $env['AUDIT_MONGO_ENABLED'] = '0';
        $null = ['file', '/dev/null', 'w'];
        $this->server = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $this->tmp . '/prepend.php', '-d', 'session.save_path=' . $this->tmp . '/sessions', '-S', '127.0.0.1:' . $this->port, '-t', dirname(__DIR__, 2) . '/public'], [1 => $null, 2 => $null], $pipes, null, $env);
        for ($i = 0; $i < 60; $i++) {
            usleep(50000);
            if ($c = @fsockopen('127.0.0.1', $this->port, $no, $msg, 0.2)) { fclose($c); return; }
        }
        $this->fail('the dev server never accepted connections');
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) { proc_terminate($this->server); proc_close($this->server); }
        if (!isset($this->tmp)) return;
        array_map('unlink', array_filter(array_merge(glob($this->tmp . '/*') ?: [], glob($this->tmp . '/sessions/*') ?: []), 'is_file'));
        @rmdir($this->tmp . '/sessions');
        array_map('unlink', glob($this->tmp . '/ellsms-send-meter-test/*') ?: []);
        @rmdir($this->tmp . '/ellsms-send-meter-test');
        @rmdir($this->tmp);
        $db = \db();
        $db->exec("DELETE FROM ellsms_hidden_messages WHERE source = 'attempt' AND message_id = {$this->attemptId}");
        $db->exec("DELETE FROM ellsms_api_message_attempts WHERE attempt_id = {$this->attemptId}");
        foreach (['ellsms_api_messages', 'ellsms_message_attempts', 'ellsms_api_traffic', 'ellsms_api_keys', 'ellsms_organization_allowed_ips'] as $table) {
            $db->exec("DELETE FROM {$table} WHERE organization_id = {$this->orgId}");
        }
        $db->exec("DELETE FROM ellsms_settings WHERE skey = 'api_ip_allowlist_enabled.{$this->orgId}'");
        $db->exec("DELETE FROM ellsms_user_menu_overrides WHERE user_id = {$this->userId}");
    }

    /** @return array{0: int, 1: array} */
    private function state(string $id): array
    {
        $ch = curl_init("http://127.0.0.1:{$this->port}/api/v1/messages/{$id}/state");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->rawKey]]);
        $body = (string)curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), (array)json_decode($body, true)];
    }

    /** @return array<string, int> */
    private function counters(): array
    {
        return array_map('intval', \db()->query("SHOW GLOBAL STATUS WHERE Variable_name IN ('Com_select','Com_stmt_prepare','Com_insert','Com_update')")->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /** app/StateMeter.php: the live counter of /admin/queue/monitor sees each request, its customer and its errors. */
    public function testEveryStateRequestIsCountedInTheLiveMeter(): void
    {
        $this->assertSame(200, $this->state($this->publicId)[0]);
        $this->assertSame(200, $this->state($this->publicId)[0]);
        $this->assertSame(404, $this->state('4026740600623808506')[0]);
        usleep(200000); // counted after the answer went out
        $GLOBALS['__send_meter_dir'] = $dir = $this->tmp . '/ellsms-send-meter-test';
        try {
            $snap = state_meter_snapshot(time() + 1);
            $this->assertSame([2, 1], [$snap['routes']['messages']['today'], $snap['routes']['messages']['today_refused']]);
            $this->assertSame(2, $snap['organizations'][$this->orgId]['today']);
            $this->assertGreaterThan(0, $snap['avg_ms']);
        } finally {
            unset($GLOBALS['__send_meter_dir']);
        }
    }

    public function testOneStateRequestStaysWithinItsDatabaseBudget(): void
    {
        foreach ([$this->publicId, (string)message_public_id('attempt', $this->attemptId)] as $id) {
            [$status, $body] = $this->state($id); // the first one also touches last_used_at
            $this->assertSame(200, $status, json_encode($body));
            $this->assertSame('delivered', $body['data']['state']);
            $best = null;
            for ($i = 0; $i < 3; $i++) { // the smallest of three: other clients of the server also count
                $before = $this->counters();
                $this->state($id);
                $after = $this->counters();
                $cost = [];
                foreach ($after as $name => $n) $cost[$name] = $n - $before[$name];
                if ($best === null || array_sum($cost) < array_sum($best)) $best = $cost;
            }
            $this->assertLessThanOrEqual(self::MAX_QUERIES, $best['Com_select'], $id . ' ' . json_encode($best));
            $this->assertSame([0, 0], [$best['Com_insert'], $best['Com_update']], 'a read writes nothing');
            $this->assertLessThanOrEqual(1, $best['Com_stmt_prepare'], 'one round trip per query (1 = this test reading the counters)');
        }
    }

    public function testAccessIsStillCheckedOnEveryRequest(): void
    {
        $db = \db();
        $id = (string)message_public_id('attempt', $this->attemptId);
        $this->assertSame(200, $this->state($id)[0]);

        $db->exec("INSERT INTO ellsms_user_menu_overrides (user_id, menu_key, mode) VALUES ({$this->userId}, 'send', 'deny')");
        $this->assertSame(403, $this->state($id)[0], 'the menu was closed for the key\'s creator');
        $db->exec("DELETE FROM ellsms_user_menu_overrides WHERE user_id = {$this->userId}");
        $this->assertSame(200, $this->state($id)[0]);

        set_setting('api_ip_allowlist_enabled.' . $this->orgId, '1');
        $this->assertSame(403, $this->state($id)[0], 'the allowlist was switched on');
        set_setting('api_ip_allowlist_enabled.' . $this->orgId, '0');

        $db->exec("INSERT INTO ellsms_hidden_messages (source, message_id, hidden_by) VALUES ('attempt', {$this->attemptId}, {$this->userId})");
        $this->assertSame(404, $this->state($id)[0], 'an admin removed the message');
        $db->exec("DELETE FROM ellsms_hidden_messages WHERE source = 'attempt' AND message_id = {$this->attemptId}");

        $db->exec("UPDATE ellsms_organizations SET status = 'disabled' WHERE id = {$this->orgId}");
        $this->assertSame(401, $this->state($id)[0]);
        $db->exec("UPDATE ellsms_organizations SET status = 'active' WHERE id = {$this->orgId}");
        $db->exec("UPDATE ellsms_api_keys SET status = 'revoked' WHERE id = {$this->keyId}");
        $this->assertSame(401, $this->state($id)[0], 'a revoked key stops at once');
    }

    public function testEveryRequestIsCountedOnce(): void
    {
        $traffic = fn(): int => (int)\db()->query("SELECT COALESCE(SUM(requests), 0) FROM ellsms_api_traffic WHERE api_key_id = {$this->keyId}")->fetchColumn();
        for ($i = 0; $i < 5; $i++) $this->state($this->publicId);
        $this->assertSame(0, $traffic(), 'still in the buffer');
        sleep(API_COUNTERS_FLUSH_SECONDS + 1);
        $this->state($this->publicId);
        $this->assertSame(6, $traffic());
    }

    public function testTheKeysLastUseIsWrittenOnceAMinute(): void
    {
        $db = \db();
        $db->exec("UPDATE ellsms_api_keys SET last_used_at = NOW() - INTERVAL 30 SECOND WHERE id = {$this->keyId}");
        $age = fn(): int => (int)$db->query("SELECT TIMESTAMPDIFF(SECOND, last_used_at, NOW()) FROM ellsms_api_keys WHERE id = {$this->keyId}")->fetchColumn();
        $this->state($this->publicId);
        $this->assertGreaterThanOrEqual(30, $age());
        $db->exec("UPDATE ellsms_api_keys SET last_used_at = NOW() - INTERVAL 61 SECOND WHERE id = {$this->keyId}");
        $this->state($this->publicId);
        $this->assertLessThan(30, $age());
    }

    public function testApiRequestsStartNoSessionAndSendTheirLength(): void
    {
        $head = function (string $path, array $headers = []): string {
            $ch = curl_init("http://127.0.0.1:{$this->port}{$path}");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => $headers]);
            return strtolower((string)curl_exec($ch));
        };
        $files = fn(): int => count(glob($this->tmp . '/sessions/sess_*') ?: []);

        $response = $head("/api/v1/messages/{$this->publicId}/state", ['Authorization: Bearer ' . $this->rawKey]);
        $this->assertStringContainsString(' 200 ', strtok($response, "\r\n"));
        [$headers, $body] = explode("\r\n\r\n", $response, 2);
        $this->assertStringContainsString('content-length: ' . strlen($body), $headers, 'the client must not wait for what runs after the answer');
        $this->assertStringNotContainsString('set-cookie', $headers);
        $head('/health.php');
        $this->assertSame(0, $files(), 'a session file per request filled the session directory');

        $this->assertStringContainsString('set-cookie: ellsms_session=', $head('/login.php'), 'pages still have one');
        $this->assertSame(1, $files());
    }

    public function testCountsSurviveAFailedFlush(): void
    {
        $now = time();
        @unlink(api_counters_path());
        try {
            api_counters_add(['requests' => ['speedtest|GET|2xx' => 2], 'duration_ms' => ['speedtest|GET|2xx' => 9]], $now);
            api_counters_add(['traffic' => ['not-a-date|1|0|1' => 1]], $now + 10); // this flush fails as a whole
            $sum = fn(): int => (int)\db()->query("SELECT COALESCE(SUM(request_count), 0) FROM ellsms_api_request_metrics WHERE route = 'speedtest'")->fetchColumn();
            $this->assertSame(0, $sum());
            $kept = json_decode((string)file_get_contents(api_counters_path()), true);
            $this->assertSame(2, $kept['counts']['requests']['speedtest|GET|2xx']);
        } finally {
            @unlink(api_counters_path());
        }
    }
}
