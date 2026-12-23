<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/MobileApi.php';
require_once dirname(__DIR__, 2) . '/app/MobileAdmin.php';

/** app/MobileAdmin.php — the pure parts: the app's shape of the API monitor and queue snapshots. */
final class MobileAdminTest extends TestCase
{
    private static function snapshot(array $override = []): array
    {
        return array_replace_recursive([
            'state' => 'ok', 'snapshot_at' => 1000,
            'collector' => ['state' => 'healthy', 'last_success' => 999, 'lag_seconds' => 1, 'pending' => 0, 'gaps' => 0, 'ingested' => 5000],
            'totals' => ['n' => 120, 's2' => 100, 's429' => 5, 's5' => 2, 'p95' => 200],
            'window' => ['coverage_complete' => true, 'bucket_seconds' => 60],
            'live' => [['bucket' => 997, 'rps' => 4, 's429' => 1, 's5' => 0, 'complete' => true], ['bucket' => 998, 'rps' => 6, 's429' => 0, 's5' => 0, 'complete' => true],
                       ['bucket' => 999, 'rps' => null, 's429' => null, 's5' => null, 'complete' => false]],
            'history' => [['bucket' => 0, 'rps' => 2, 's429' => 60, 's5' => 0], ['bucket' => 60, 'rps' => 1.5, 's429' => 0, 's5' => 30]],
            'top' => ['state' => 'ok', 'routes' => [['route' => '/api/v1/messages', 'method' => 'POST', 'n' => 90, 's429' => 5, 's5' => 2]],
                      'ips' => [['ip_label' => '192.0.2.0/24', 'ip_hash' => 'secret-hash', 'n' => 80, 's429' => 5, 's5' => 0]],
                      'actors' => [['authenticated_user_id' => 7, 'auth_kind' => 'mobile', 'organization_id' => 3, 'n' => 11, 's429' => 0, 's5' => 0]],
                      'events' => [['ip_label' => 'private']]],
        ], $override);
    }

    public function testMonitorPayload(): void
    {
        $p = mobile_api_monitor_payload(self::snapshot(), [7 => 'demo']);
        self::assertTrue($p['available']);
        self::assertSame(['اتصال فعال', 'ok'], [$p['state_label'], $p['level']]);
        self::assertSame(6.0, $p['rps']);
        self::assertSame(200.0, $p['totals']['p95']);
        self::assertNull($p['totals']['s504']);
        self::assertNull($p['live'][2]['rps'], 'an uncovered second is unknown, not zero');
        self::assertSame(1.0, $p['history'][0]['s429'], '60 rejections in a 60-second bucket');
        self::assertSame(0.5, $p['history'][1]['s5']);
        self::assertSame('demo', $p['users'][0]['username']);
        self::assertStringNotContainsString('secret-hash', (string)json_encode($p));
        self::assertArrayNotHasKey('events', $p);
    }

    public function testMonitorNeverPretendsZeroWithoutCoverage(): void
    {
        $stale = mobile_api_monitor_payload(self::snapshot(['collector' => ['state' => 'disconnected']]));
        self::assertNull($stale['rps']);
        self::assertSame('error', $stale['level']);
        self::assertNull(mobile_api_monitor_payload(self::snapshot(['window' => ['coverage_complete' => false], 'totals' => ['n' => 0]]))['totals']['n']);
        foreach (['disabled', 'unconfigured', 'unavailable'] as $state) {
            $p = mobile_api_monitor_payload(['state' => $state]);
            self::assertFalse($p['available']);
            self::assertSame($state, $p['state']);
            self::assertNotSame('وضعیت نامشخص', $p['state_label']);
        }
    }

    public function testMonitorFiltersAreTheKnownPublicOnes(): void
    {
        self::assertSame(['range' => '1h', 'route' => 'all', 'method' => 'all', 'status' => 'all', 'reveal' => false],
            mobile_api_monitor_filters(['range' => '99y', 'route' => '/etc', 'reveal' => '1', 'ip' => '192.0.2.1', 'method' => ['x']], ['/api/v1/me']));
        self::assertSame(['range' => '7d', 'route' => '/api/v1/me', 'method' => 'GET', 'status' => '5xx', 'reveal' => false],
            mobile_api_monitor_filters(['range' => '7d', 'route' => '/api/v1/me', 'method' => 'GET', 'status' => '5xx'], ['/api/v1/me']));
        self::assertContains('/api/mobile/v1/admin/api-monitor', mobile_api_monitor_routes());
    }

    public function testQueuePayload(): void
    {
        $queues = array_fill_keys(array_keys(queue_monitor_definitions()), queue_monitor_row());
        $queues['bulk'] = queue_monitor_row(500, null, 0, 0, 300);
        $queues['import'] = queue_monitor_row(3, 0, 0, 0, 9000);
        $queues['forward'] = null;
        $p = mobile_queue_payload(['generated_at' => 1, 'workers' => 2, 'queues' => $queues, 'draining' => 0,
            'jobs' => [['id' => 9, 'user_id' => 7, 'type' => 'onetomany', 'title' => 'نوروز', 'status' => 'processing', 'total_rows' => 1000, 'sent_rows' => 400, 'failed_rows' => 100, 'pending_count' => 500, 'processing_count' => 0]],
            'providers' => [['provider_key' => 'magfa', 'status' => 'down', 'consecutive_failures' => 4]]], queue_monitor_definitions(), [7 => 'demo']);
        self::assertSame(500, $p['totals']['ready'], 'import counts files, not messages');
        self::assertSame(300, $p['totals']['oldest_age']);
        self::assertTrue($p['stalled']);
        self::assertSame([50, 'demo', 'پیامک انبوه'], [$p['jobs'][0]['progress'], $p['jobs'][0]['username'], $p['jobs'][0]['type']]);
        self::assertSame('قطعی', $p['providers'][0]['status_label']);
        $byKey = array_column($p['queues'], null, 'key');
        self::assertFalse($byKey['forward']['readable']);
        self::assertNull($byKey['bulk']['delayed']);
    }
}
