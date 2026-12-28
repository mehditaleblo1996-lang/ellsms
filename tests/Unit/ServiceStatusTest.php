<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/ServiceStatus.php';

/** When a background service counts as up, down, stuck or failing (app/ServiceStatus.php). */
final class ServiceStatusTest extends TestCase
{
    private const DEF = ['label' => 'x', 'severity' => 'critical', 'busy' => 1800, 'queues' => [], 'does' => 'y'];

    private function row(array $over = []): array
    {
        return $over + ['age' => 5, 'interval_s' => 8, 'stopped_at' => null, 'conn_id' => 7, 'connected' => true, 'crashes' => 0, 'crash_age' => null,
            'passes' => [], 'detail' => '', 'last_error' => '', 'error_age' => null];
    }

    private function state(array $rows, ?int $expected = 1): string
    {
        return service_status_evaluate(self::DEF, $rows, $expected)['state'];
    }

    public function testAReportingServiceIsOkAndASilentOneIsDown(): void
    {
        self::assertSame('ok', $this->state([$this->row()]));
        self::assertSame('down', $this->state([$this->row(['age' => 400, 'connected' => false])]));
        self::assertSame('critical', service_status_evaluate(self::DEF, [$this->row(['age' => 400, 'connected' => false])], 1)['severity']);
        self::assertSame('down', $this->state([$this->row(['stopped_at' => '2027-01-01 00:00:00'])]));
    }

    public function testALongPassIsBusyUntilItsLimitAndThenStuck(): void
    {
        self::assertSame('busy', $this->state([$this->row(['age' => 900])]));
        self::assertSame('busy', $this->state([$this->row(['age' => 900, 'connected' => null])]), 'no answer about the connection');
        self::assertSame('down', $this->state([$this->row(['age' => 2000])]));
        self::assertSame('down', $this->state([$this->row(['age' => 900, 'conn_id' => null, 'connected' => null])]), 'a supervisor never goes silent');
    }

    public function testASlowPollerIsNotDeadBetweenItsPasses(): void
    {
        self::assertSame('ok', $this->state([$this->row(['age' => 700, 'interval_s' => 300, 'connected' => false])]));
    }

    public function testMissingCopiesAndOldContainers(): void
    {
        $old = $this->row(['age' => 5000, 'connected' => false]);
        self::assertSame('ok', $this->state([$this->row(), $old]), 'the container a deploy replaced');
        self::assertSame('warn', $this->state([$this->row(), $old], 2));
        self::assertSame('off', $this->state([$old], null));
        self::assertSame('ok', $this->state([$this->row()], null));
        self::assertSame('unknown', $this->state([]));
    }

    public function testRestartLoopsAndPassesThatKeepFailing(): void
    {
        self::assertSame('warn', $this->state([$this->row(['crashes' => 3, 'crash_age' => 60])]));
        self::assertSame('ok', $this->state([$this->row(['crashes' => 3, 'crash_age' => 5000])]));
        self::assertSame('ok', $this->state([$this->row(['passes' => ['worker.pass.bulk' => ['at' => 1, 'ms' => 1, 'ok' => false, 'fails' => 4]]])]));
        $bad = service_status_evaluate(self::DEF, [$this->row(['passes' => ['worker.pass.bulk' => ['at' => 1, 'ms' => 1, 'ok' => false, 'fails' => 5]]])], 1);
        self::assertSame('warn', $bad['state']);
        self::assertStringContainsString('ارسال انبوه', $bad['reason']);
    }

    public function testEveryBackgroundContainerIsInTheCatalog(): void
    {
        $compose = (string)file_get_contents(dirname(__DIR__, 2) . '/docker-compose.yml');
        preg_match_all('/^  ([a-z][a-z0-9-]*):\n(?:(?!^  [a-z]).*\n)*?    command: .*cron\//m', $compose, $m);
        self::assertGreaterThan(10, count($m[1]));
        self::assertSame([], array_values(array_diff($m[1], array_keys(service_status_catalog()), ['health-watchdog'])), 'add new workers to service_status_catalog()');
    }
}
