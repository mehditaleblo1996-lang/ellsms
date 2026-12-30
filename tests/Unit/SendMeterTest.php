<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** app/SendMeter.php — the live send counter: files only, no database. */
final class SendMeterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ellsms-send-meter-' . bin2hex(random_bytes(6));
        $GLOBALS['__send_meter_dir'] = $this->dir;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) unlink($file);
        if (is_dir($this->dir)) rmdir($this->dir);
        unset($GLOBALS['__send_meter_dir']);
    }

    public function testWindowsGatewaysAndSources(): void
    {
        $now = strtotime('2026-12-30 14:00:00');
        send_meter_from('bulk', static function () use ($now): void {
            send_meter_record(3, 200, 5, $now - 1);
            send_meter_record(3, 100, 0, $now - 30);
            send_meter_record(3, 40, 0, $now - 1800);
        });
        send_meter_from('api', static fn() => send_meter_record(7, 10, 0, $now - 10));
        send_meter_record(7, 1000, 0, $now - 7200); // no source set: the send context's channel, «panel»

        $snap = send_meter_snapshot($now);

        self::assertSame(21.0, round($snap['total']['rate'], 3));
        self::assertSame(310, $snap['total']['minute']);
        self::assertSame(5, $snap['total']['minute_refused']);
        self::assertSame(350, $snap['total']['hour']);
        self::assertSame(1350, $snap['total']['today']);
        self::assertSame($now - 1, $snap['total']['last_at']);
        self::assertSame([3, 7], array_keys($snap['gateways']), 'the fastest gateway first');
        self::assertSame(340, $snap['gateways'][3]['today']);
        self::assertSame(['bulk', 'api', 'panel'], array_keys($snap['sources']));
        self::assertSame(1000, $snap['sources']['panel']['today']);
    }

    public function testTheSecondStillRunningIsNotCountedInTheSpeed(): void
    {
        $now = strtotime('2026-12-30 14:00:00');
        send_meter_record(1, 50, 0, $now);
        self::assertSame(0, send_meter_snapshot($now)['total']['minute']);
        self::assertSame(50, send_meter_snapshot($now)['total']['today']);
        self::assertSame(50, send_meter_snapshot($now + 1)['total']['minute']);
    }

    public function testTheLastHourCrossesMidnightAndOldDaysArePruned(): void
    {
        $midnight = strtotime('2026-12-30 00:00:00');
        send_meter_record(1, 9, 0, $midnight - 3 * 86400);
        send_meter_record(1, 30, 0, $midnight - 1);
        send_meter_record(1, 4, 0, $midnight);

        foreach ([$midnight => [30, 0], $midnight + 5 => [34, 4]] as $now => [$minute, $today]) {
            $total = send_meter_snapshot($now)['total'];
            self::assertSame($minute, $total['minute']);
            self::assertSame($now === $midnight ? 4 : $today, $total['today']);
        }
        self::assertSame([], glob($this->dir . '/20261227.*'), 'files older than yesterday are deleted');
    }

    public function testStateRequestsAreCountedApartFromTheSends(): void
    {
        $now = strtotime('2026-12-30 14:00:00');
        send_meter_record(3, 7, 0, $now - 2);
        for ($i = 1; $i <= 20; $i++) state_meter_record('api_handle_messages_state', 12, 200, 10.0, $now - 2);
        state_meter_record('api_handle_messages_state', 12, 404, 30.0, $now - 2);
        state_meter_record('api_handle_bulk_jobs_state', 40, 200, 40.0, $now - 100);
        state_meter_record('api_handle_messages_state', null, 401, 9.0, $now - 100); // unknown key: no customer
        state_meter_record('api_handle_balance', 12, 200, 5.0, $now - 2);            // not a state route

        $state = state_meter_snapshot($now);
        self::assertSame(2.0, round($state['total']['rate'], 3));
        self::assertSame([20, 1], [$state['total']['minute'], $state['total']['minute_refused']]);
        self::assertSame([21, 2], [$state['total']['today'], $state['total']['today_refused']]);
        self::assertSame(['messages', 'bulk'], array_keys($state['routes']));
        self::assertSame([12, 40], array_keys($state['organizations']));
        self::assertEqualsWithDelta(230 / 21, $state['avg_ms'], 0.001);

        self::assertSame(7, send_meter_snapshot($now)['total']['today'], 'state requests never count as sends');
        self::assertSame([3], array_keys(send_meter_snapshot($now)['gateways']));
    }

    public function testGaugeAndTrendChart(): void
    {
        require_once dirname(__DIR__, 2) . '/app/views/meter-charts.php';
        $now = strtotime('2026-12-30 14:00:00');
        send_meter_record(1, 500, 0, $now - 1200);  // the hour's peak: 50 per second, older than the chart
        send_meter_record(1, 100, 0, $now - 5);     // now: 10 per second
        send_meter_record(2, 100, 0, $now - 8);     // the same ten seconds, another gateway
        $total = send_meter_snapshot($now)['total'];

        $gauge = meter_gauge_html('send', $total, 'پیام در ثانیه');
        self::assertStringContainsString('data-value="40"', $gauge);
        self::assertStringContainsString('اوج یک ساعت گذشته: ۵۰', $gauge);

        preg_match('/data-points="([^"]+)"/', meter_chart_html('send', $total, $now, 'پیام در ثانیه'), $m);
        $points = json_decode(html_entity_decode($m[1]), true);
        self::assertCount(60, $points);
        self::assertSame(['t' => '۱۳:۵۹:۵۰', 'v' => '۲۰', 'y' => 0], $points[59]);
        self::assertSame('۰', $points[0]['v']);

        $empty = send_meter_empty_row();
        self::assertStringContainsString('data-value="0"', meter_gauge_html('send', $empty, 'x'));
        self::assertStringContainsString('0,100', meter_chart_html('send', $empty, $now, 'x'));
        self::assertSame([1.0, 5.0, 500.0, 1000.0], array_map('meter_chart_top', [0.0, 3.2, 500.0, 501.0]));
    }

    public function testNothingRecordedAndAnUnwritableFolder(): void
    {
        self::assertSame(0, send_meter_snapshot()['total']['today']);
        $GLOBALS['__send_meter_dir'] = '/dev/null/nowhere';
        send_meter_record(1, 5, 0); // must not throw
        self::assertSame([], send_meter_snapshot()['gateways']);
    }

    public function testParallelProcessesLoseNoCount(): void
    {
        if (!function_exists('pcntl_fork')) self::markTestSkipped('pcntl is not available');
        $now = strtotime('2026-12-30 14:00:00');
        $children = [];
        for ($p = 0; $p < 4; $p++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                for ($i = 0; $i < 500; $i++) send_meter_record(1, 1, 0, $now);
                posix_kill(posix_getpid(), SIGKILL); // skip PHPUnit's shutdown in the child
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) pcntl_waitpid($pid, $status);
        self::assertSame(2000, send_meter_snapshot($now + 1)['total']['minute']);
        self::assertSame(2000, send_meter_snapshot($now + 1)['total']['today']);
    }
}
