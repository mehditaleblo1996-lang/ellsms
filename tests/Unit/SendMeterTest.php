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
