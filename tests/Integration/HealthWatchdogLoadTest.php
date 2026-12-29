<?php

declare(strict_types=1);

namespace Tests\Integration;

/** The watchdog's API pressure checks against real tables (docs/api-traffic-and-pressure.md). */
final class HealthWatchdogLoadTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/app/HealthWatchdog.php';
        db()->exec('DELETE FROM ellsms_api_request_metrics');
    }

    private function metric(string $status, int $count, int $ms): void
    {
        db()->prepare('INSERT INTO ellsms_api_request_metrics (route, method, status_bucket, request_count, total_duration_ms) VALUES (\'r\', \'GET\', ?, ?, ?)
                       ON DUPLICATE KEY UPDATE request_count = request_count + VALUES(request_count), total_duration_ms = total_duration_ms + VALUES(total_duration_ms)')
            ->execute([$status, $count, $ms]);
    }

    public function testApiPressureIsMeasuredBetweenTwoPasses(): void
    {
        $cfg = \health_watchdog_config();
        $snapshot = null;
        $check = static function (int $now) use (&$snapshot, $cfg): array {
            return array_column(\health_watchdog_check_api_load(db(), $snapshot, $now, $cfg), 'severity', 'key');
        };
        $this->metric('2xx', 1000, 9_000_000); // slow, but before the first pass
        $this->assertSame([], $check(1000), 'nothing to compare with yet');
        $this->metric('2xx', 100, 5_000);
        $this->assertSame(['load:api_latency' => null, 'load:api_errors' => null], $check(1060));
        $this->metric('2xx', 90, 400_000);
        $this->metric('5xx', 10, 0);
        $this->assertSame(['load:api_latency' => 'warning', 'load:api_errors' => 'warning'], $check(1120));
        $this->metric('5xx', 5, 100_000);
        $this->assertSame(['load:api_latency' => null, 'load:api_errors' => null], $check(1180), 'five requests are not load');
        $this->metric('5xx', 500, 9_000_000);
        $this->assertSame([], $check(9000), 'the watchdog was stopped for long');
    }

    public function testAPressureAlertNamesTheBusiestCustomersAndOldTrafficIsPruned(): void
    {
        $now = time();
        $user = 'busy_' . bin2hex(random_bytes(4));
        db()->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?, 1, 0)')->execute([$user]);
        $userId = (int)db()->lastInsertId();
        $org = (int)create_organization($userId, 'Busy')['organization_id'];
        $keyId = (int)api_key_create($org, $userId, 'mainKey', [\ApiScopes::BALANCE_READ])['id'];
        $ins = db()->prepare('INSERT INTO ellsms_api_traffic (minute_at, api_key_id, organization_id, requests) VALUES (?, ?, ?, ?)');
        $ins->execute([date('Y-m-d H:i:00', $now - 60), $keyId, $org, 1234]);
        $ins->execute([date('Y-m-d H:i:00', $now - 8 * 86400), $keyId, $org, 5]);

        $runtime = [];
        $cfg = ['db_running_warn' => 1, 'db_running_critical' => 100000] + \health_watchdog_config();
        $results = array_column(\health_watchdog_check_load(db(), $runtime, [], 10, $now, $cfg), null, 'key');
        $this->assertFalse($results['load:db']['ok']);
        $this->assertStringContainsString("{$user} (کلید {$keyId}، mainKey): 1,234", $results['load:db']['detail']);
        $this->assertTrue($results['load:app']['ok']);
        $this->assertSame('', $results['load:app']['detail']);
        $this->assertArrayHasKey('api_load', $runtime);
        $st = db()->prepare('SELECT requests FROM ellsms_api_traffic WHERE api_key_id = ?');
        $st->execute([$keyId]);
        $this->assertSame([1234], array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testASlowCustomerIsNamedByKeyOrUser(): void
    {
        $user = 'slow_' . bin2hex(random_bytes(4));
        db()->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?, 1, 0)')->execute([$user]);
        $userId = (int)db()->lastInsertId();
        $org = (int)create_organization($userId, 'Slow')['organization_id'];
        $keyId = (int)api_key_create($org, $userId, 'shop', [\ApiScopes::BALANCE_READ])['id'];
        $this->assertSame(["key:{$keyId}" => "{$user} (کلید {$keyId}، shop)", "user:{$userId}" => "{$user} (url_send)"],
            \health_watchdog_customer_names(db(), [['api_key_id' => $keyId, 'user_id' => 0], ['api_key_id' => 0, 'user_id' => $userId], ['api_key_id' => 0, 'user_id' => 0]]));
    }

    public function testThePlansOwnRequestLimitAppliesInAlertMode(): void
    {
        require_once dirname(__DIR__, 2) . '/app/Api/RateLimit.php';
        putenv('API_RATE_LIMIT_MODE=alert');
        putenv('BILLING_ENABLED=1');
        try {
            db()->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?, 1, 0)')->execute(['plan_' . bin2hex(random_bytes(4))]);
            $userId = (int)db()->lastInsertId();
            $org = (int)create_organization($userId, 'Planned')['organization_id'];
            $code = 'rate-' . bin2hex(random_bytes(4));
            db()->prepare("INSERT INTO ellsms_plans (code, name, status, is_default, is_public, billing_period, price_amount, currency, trial_days)
                           VALUES (?, 'P', 'active', 0, 1, 'monthly', 0, 'IRR', 0)")->execute([$code]);
            $plan = (int)db()->lastInsertId();
            db()->prepare("INSERT INTO ellsms_plan_limits (plan_id, limit_key, limit_value, reset_period, enforcement) VALUES (?, ?, 4, 'never', 'hard')")
                ->execute([$plan, \Limits::API_REQUESTS_PER_MINUTE]);
            $this->assertTrue(subscription_create($org, $plan)['ok']);
            if ((int)date('s') > 55) {
                sleep(6); // keep all five requests in one minute
            }
            $principal = ['api_key_id' => 987654, 'organization_id' => $org];
            for ($i = 0; $i < 4; $i++) {
                $this->assertTrue(api_rate_limit_check($principal)['ok']);
            }
            $limited = api_rate_limit_check($principal);
            $this->assertFalse($limited['ok']);
            $this->assertGreaterThan(0, $limited['retry_after']);
            $this->assertLessThanOrEqual(60, $limited['retry_after']);
        } finally {
            putenv('API_RATE_LIMIT_MODE');
            putenv('BILLING_ENABLED');
        }
    }

    public function testAHeavySenderIsReportedAndItsAlertClosesWhenItCalmsDown(): void
    {
        $now = time();
        $cfg = ['traffic_warn' => 100] + \health_watchdog_config();
        db()->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?, 1, 0)')->execute(['heavyuser']);
        $userId = (int)db()->lastInsertId();
        db()->prepare('INSERT INTO ellsms_api_traffic (minute_at, api_key_id, user_id, requests) VALUES (?, 0, ?, 101)')
            ->execute([date('Y-m-d H:i:00', $now - 60), $userId]);
        $key = 'traffic:user:' . $userId;
        $r = array_column(\health_watchdog_check_heavy_senders(db(), [], $now, $cfg), null, 'key')[$key];
        $this->assertSame([false, 'warning'], [$r['ok'], $r['severity']]);
        $this->assertStringContainsString('heavyuser (url_send)', $r['title']);
        $open = [$key => ['title' => $r['title']]];
        $this->assertTrue(array_column(\health_watchdog_check_heavy_senders(db(), $open, $now + 60, $cfg), 'ok', 'key')[$key]);
        $this->assertSame([], \health_watchdog_check_heavy_senders(db(), [], $now, ['traffic_warn' => 0] + $cfg));
    }
}
