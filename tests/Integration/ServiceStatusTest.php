<?php

declare(strict_types=1);

namespace Tests\Integration;

require_once dirname(__DIR__, 2) . '/app/HealthWatchdog.php';
require_once dirname(__DIR__, 2) . '/app/Scheduler.php';

/** Services report themselves and the watchdog alerts on a missing one (app/ServiceStatus.php). */
final class ServiceStatusTest extends IntegrationTestCase
{
    /** Starts a tiny service in its own process; $code runs after start(). */
    private function service(string $code): array
    {
        $script = sys_get_temp_dir() . '/ellsms_service_' . bin2hex(random_bytes(5)) . '.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 2) . '/app/backend.php', true) . '; Logger::setCliMirror(false);'
            . "ServiceReporter::start('import-worker', 5); ServiceReporter::markStoppedOnExit(); " . $code);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $out);
        unlink($script);
        return db()->query("SELECT * FROM ellsms_service_status WHERE service = 'import-worker'")->fetch() ?: [];
    }

    private function clear(): void
    {
        db()->exec("DELETE FROM ellsms_service_status");
        db()->exec("DELETE FROM ellsms_health_checks");
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (db()->inTransaction()) db()->commit(); // the services write from their own processes
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
        parent::tearDown();
    }

    private function check(string $key, int $firstSeen = 0): ?array
    {
        foreach (service_status_checks(db(), $firstSeen, time()) as $r) {
            if ($r['key'] === $key) return $r;
        }
        return null;
    }

    public function testAServiceReportsItsPassesErrorsAndCleanStop(): void
    {
        $row = $this->service("Metrics::time('import_worker.pass', fn() => 1); Logger::error('import.failed', ['exception' => new RuntimeException('boom')]); ServiceReporter::beat();");
        self::assertNotNull($row['stopped_at']);
        self::assertSame(0, (int)$row['crashes']);
        self::assertSame(1, (int)$row['errors']);
        self::assertSame('import.failed: boom', $row['last_error']);
        self::assertTrue(json_decode($row['passes'], true)['import_worker.pass']['ok']);
        self::assertFalse($this->check('service:import-worker')['ok'], 'stopped');
    }

    public function testKilledProcessesCountAsCrashesAndRaiseAnAlert(): void
    {
        $kill = 'ServiceReporter::beat(); posix_kill(getmypid(), SIGKILL);';
        for ($i = 0; $i < 4; $i++) $row = $this->service($kill);
        self::assertSame(3, (int)$row['crashes']);
        $check = $this->check('service:import-worker');
        self::assertFalse($check['ok']);
        self::assertSame('critical', $check['severity']);
    }

    public function testNothingIsWrittenInsideTheServicesOwnTransaction(): void
    {
        self::assertSame([], $this->service("db()->beginTransaction(); ServiceReporter::beat(); db()->rollBack();"));
    }

    public function testAServiceThatNeverReportedIsGivenTimeAfterAnUpgrade(): void
    {
        self::assertNull($this->check('service:import-worker', time() - 60));
        self::assertFalse($this->check('service:import-worker', time() - 3600)['ok']);
        self::assertTrue($this->check('service:bulk-worker', time() - 3600)['ok'], 'no replicas configured');
    }

    public function testSavedChecksKeepWhenTheStateChanged(): void
    {
        service_status_save_checks(db(), [health_watchdog_ok('db_connect', 'دیتابیس')]);
        db()->exec("UPDATE ellsms_health_checks SET since = UTC_TIMESTAMP() - INTERVAL 1 HOUR");
        service_status_save_checks(db(), [health_watchdog_ok('db_connect', 'دیتابیس')]);
        self::assertGreaterThan(3500, (int)service_status_saved_checks(db())[0]['lasted']);
        service_status_save_checks(db(), [health_watchdog_fail('db_connect', 'critical', 'قطع', 'x')]);
        self::assertLessThan(60, (int)service_status_saved_checks(db())[0]['lasted']);
    }

    public function testAFailedAndALateJob(): void
    {
        db()->exec("DELETE FROM ellsms_scheduler_runs");
        $st = db()->prepare('INSERT INTO ellsms_scheduler_runs (job, last_started_at, last_exit_code, consecutive_failures) VALUES (?, ?, ?, ?)');
        $st->execute(['backup', date('Y-m-d H:i:s'), 1, 2]);
        $st->execute(['login-alerts', date('Y-m-d H:i:s', time() - 7200), 0, 0]);
        $st->execute(['price-changes', date('Y-m-d H:i:s', time() - 90), 0, 0]);
        $jobs = service_status_jobs(new \DateTimeImmutable());
        db()->exec("DELETE FROM ellsms_scheduler_runs");
        self::assertSame(['failed', 'late', 'ok', 'never'], [$jobs['backup']['state'], $jobs['login-alerts']['state'], $jobs['price-changes']['state'], $jobs['wallet-audit']['state']]);
    }
}
