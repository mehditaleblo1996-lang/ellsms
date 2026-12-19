<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/HealthWatchdog.php';

/**
 * app/HealthWatchdog.php without a database or network: the incident state machine (confirmation,
 * repeat, escalation, recovery), classifying MySQL errors (a full disk above all), node-exporter
 * parsing, disk thresholds, and a pass whose Telegram send fails keeping its messages for later.
 */
final class HealthWatchdogTest extends TestCase
{
    private function cfg(array $over = []): array {
        return $over + [
            'confirm' => 2, 'server' => 'srv',
            'repeat' => ['warning' => 1800, 'critical' => 300, 'emergency' => 120],
            'disk_warn' => 80, 'disk_critical' => 90,
        ];
    }

    protected function tearDown(): void {
        unset($GLOBALS['__health_watchdog_http'], $GLOBALS['__health_watchdog_telegram']);
    }

    public function testFailureIsAnnouncedAfterConfirmationThenRepeatsThenRecovers(): void
    {
        $fail = \health_watchdog_fail('db_connect', 'critical', 'اتصال به دیتابیس برقرار نیست', 'refused');
        [$s, $m] = \health_watchdog_evaluate([], [$fail], 1000, $this->cfg());
        $this->assertSame([], $m, 'one failed pass is not an incident yet');

        [$s, $m] = \health_watchdog_evaluate($s, [$fail], 1060, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringContainsString('⛔ اتصال به دیتابیس برقرار نیست', $m[0]);
        $this->assertStringContainsString('srv', $m[0]);

        [$s, $m] = \health_watchdog_evaluate($s, [$fail], 1200, $this->cfg());
        $this->assertSame([], $m, 'no repeat before the critical interval');

        [$s, $m] = \health_watchdog_evaluate($s, [$fail], 1361, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringContainsString('هنوز برقرار است', $m[0]);

        // A check that did not run (database down) keeps its state.
        [$s, $m] = \health_watchdog_evaluate($s, [], 1400, $this->cfg());
        $this->assertArrayHasKey('db_connect', $s);

        [$s, $m] = \health_watchdog_evaluate($s, [\health_watchdog_ok('db_connect', 'x')], 1600, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringContainsString('✅ برطرف شد: اتصال به دیتابیس برقرار نیست', $m[0]);
        $this->assertStringContainsString('10 دقیقه', $m[0]);
        $this->assertSame([], $s);
    }

    public function testBlipRecoversSilentlyAndEmergencyIsImmediate(): void
    {
        $blip = \health_watchdog_fail('net:telegram', 'critical', 't', 'd');
        [$s] = \health_watchdog_evaluate([], [$blip], 1, $this->cfg());
        [$s, $m] = \health_watchdog_evaluate($s, [\health_watchdog_ok('net:telegram', 't')], 2, $this->cfg());
        $this->assertSame([], $m);

        [, $m] = \health_watchdog_evaluate([], [\health_watchdog_fail('db_write', 'emergency', 'دیتابیس نمی‌تواند بنویسد', 'full')], 1, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringStartsWith('🚨', $m[0]);
    }

    public function testEscalationIsSentAtOnce(): void
    {
        $warn = \health_watchdog_fail('disk:db:/', 'warning', 'دیسک رو به اتمام', '82%');
        [$s] = \health_watchdog_evaluate([], [$warn], 1, $this->cfg());
        [$s, $m] = \health_watchdog_evaluate($s, [$warn], 2, $this->cfg());
        $this->assertCount(1, $m);
        [$s, $m] = \health_watchdog_evaluate($s, [\health_watchdog_fail('disk:db:/', 'critical', 'دیسک رو به اتمام', '93%')], 3, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringStartsWith('⛔', $m[0]);
        // Back to warning: no downgrade, no new message.
        [$s, $m] = \health_watchdog_evaluate($s, [$warn], 4, $this->cfg());
        $this->assertSame([], $m);
        $this->assertSame('critical', $s['disk:db:/']['severity']);
    }

    public function testMysqlErrorsAreClassified(): void
    {
        $this->assertSame('disk_full', \health_watchdog_db_error_kind("SQLSTATE[HY000]: General error: 1114 The table 'ellsms_health_heartbeat' is full"));
        $this->assertSame('disk_full', \health_watchdog_db_error_kind('SQLSTATE[HY000]: General error: 3 Error writing file \'/tmp/MYfd=40\' (OS errno 28 - No space left on device)'));
        $this->assertSame('disk_full', \health_watchdog_db_error_kind('SQLSTATE[HY000]: General error: 1021 Disk full (/var/lib/mysql/x); waiting for someone to free some space...'));
        $this->assertSame('read_only', \health_watchdog_db_error_kind('SQLSTATE[HY000]: General error: 1290 The MySQL server is running with the --read-only option'));
        $this->assertSame('refused', \health_watchdog_db_error_kind('SQLSTATE[HY000] [2002] Connection refused'));
        $this->assertSame('timeout', \health_watchdog_db_error_kind('SQLSTATE[HY000] [2002] Connection timed out'));
        $this->assertSame('dns', \health_watchdog_db_error_kind('SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for db failed: Name or service not known'));
        $this->assertSame('too_many_connections', \health_watchdog_db_error_kind('SQLSTATE[08004] [1040] Too many connections'));
        $this->assertSame('access_denied', \health_watchdog_db_error_kind("SQLSTATE[HY000] [1045] Access denied for user 'x'@'y'"));
        $this->assertStringContainsString('دیسک', \health_watchdog_db_error_label('disk_full'));
        $this->assertStringNotContainsString('hunter2', \health_watchdog_short_error('connect failed password=hunter2 at host'));
    }

    public function testNodeExporterFilesystemsAndDiskThresholds(): void
    {
        $metrics = <<<'TXT'
# HELP node_filesystem_avail_bytes Filesystem space available to non-root users in bytes.
node_filesystem_avail_bytes{device="/dev/sda1",fstype="ext4",mountpoint="/"} 5e+09
node_filesystem_size_bytes{device="/dev/sda1",fstype="ext4",mountpoint="/"} 1e+11
node_filesystem_avail_bytes{device="/dev/sdb1",fstype="xfs",mountpoint="/var/lib/mysql"} 6e+10
node_filesystem_size_bytes{device="/dev/sdb1",fstype="xfs",mountpoint="/var/lib/mysql"} 1e+11
node_filesystem_avail_bytes{device="tmpfs",fstype="tmpfs",mountpoint="/run"} 1e+08
node_filesystem_size_bytes{device="tmpfs",fstype="tmpfs",mountpoint="/run"} 1e+08
node_filesystem_size_bytes{device="overlay",fstype="overlay",mountpoint="/var/lib/docker/overlay2/x/merged"} 1e+11
TXT;
        $fs = \health_watchdog_parse_node_filesystems($metrics);
        $this->assertSame(['/', '/var/lib/mysql'], array_keys($fs));
        $this->assertSame(1e11, $fs['/']['total']);

        $full = \health_watchdog_disk_result('disk:db:/', 'سرور «db» (/)', 1e11, 5e9, $this->cfg());
        $this->assertFalse($full['ok']);
        $this->assertSame('critical', $full['severity']);
        $this->assertStringContainsString('95٪', $full['detail']);
        $this->assertSame('warning', \health_watchdog_disk_result('k', 'w', 100, 15, $this->cfg())['severity']);
        $this->assertTrue(\health_watchdog_disk_result('k', 'w', 100, 40, $this->cfg())['ok']);
    }

    public function testRemoteDiskAndHttpTargets(): void
    {
        $GLOBALS['__health_watchdog_http'] = static function (string $url): array {
            return match ($url) {
                'http://db:9100/metrics' => ['status' => 200, 'error' => '', 'body' =>
                    "node_filesystem_avail_bytes{fstype=\"ext4\",mountpoint=\"/\"} 1\nnode_filesystem_size_bytes{fstype=\"ext4\",mountpoint=\"/\"} 100\n"],
                'http://app/health' => ['status' => 503, 'error' => '', 'body' => '{"status":"error","checks":{"php":"ok","database":"error"}}'],
                default => ['status' => 0, 'error' => 'Could not resolve host', 'body' => ''],
            };
        };
        $cfg = $this->cfg(['network_timeout' => 1, 'node_exporters' => ['db' => 'http://db:9100/metrics', 'gone' => 'http://gone:9100/metrics'],
            'http_targets' => ['app' => 'http://app/health', 'smpp-bridge' => 'http://smpp:8090/health']]);
        $remote = array_column(\health_watchdog_check_remote_disks($cfg), null, 'key');
        $this->assertSame('critical', $remote['disk:db:/']['severity']);
        $this->assertFalse($remote['node_exporter:gone']['ok']);
        $this->assertTrue($remote['node_exporter:db']['ok']);

        $http = array_column(\health_watchdog_check_http_targets($cfg), null, 'key');
        $this->assertTrue($http['http:app']['ok'], 'a 503 from /health that only reports the database is the app being up');
        $this->assertFalse($http['http:smpp-bridge']['ok']);
    }

    public function testUndeliveredMessagesStayInTheOutboxUntilTelegramIsBack(): void
    {
        $GLOBALS['__health_watchdog_http'] = static fn(): array => ['status' => 0, 'error' => 'Connection refused', 'body' => ''];
        $sent = [];
        $up = false;
        $GLOBALS['__health_watchdog_telegram'] = static function (string $chat, string $text) use (&$sent, &$up): array {
            if (!$up) {
                return [false, 'network unreachable'];
            }
            $sent[] = $text;
            return [true, 'ok'];
        };
        $cfg = \health_watchdog_config();
        $cfg['disabled'] = ['database', 'disk', 'workers'];
        $cfg['tcp_targets'] = [];
        $cfg['http_targets'] = ['app' => 'http://app/health'];
        $cfg['confirm'] = 1;
        $runtime = ['incidents' => [], 'outbox' => [], 'telegram' => ['token' => 't', 'chat' => 'c']];

        \health_watchdog_pass($runtime, $cfg);
        $this->assertSame([], $sent);
        $this->assertCount(2, $runtime['outbox'], 'telegram + app alerts kept for later');

        $up = true;
        $GLOBALS['__health_watchdog_http'] = static fn(): array => ['status' => 200, 'error' => '', 'body' => '{}'];
        \health_watchdog_pass($runtime, $cfg);
        $this->assertSame([], $runtime['outbox']);
        $this->assertCount(4, $sent, 'the two held alerts, then their two recoveries');
        $this->assertStringContainsString('تلگرام', $sent[0]);
        $this->assertStringContainsString('✅', $sent[3]);
    }

    public function testNamedLists(): void
    {
        $this->assertSame(['db' => 'http://10.0.0.5:9100/metrics', 'x:1' => 'x:1'],
            \health_watchdog_named_list(' db = http://10.0.0.5:9100/metrics , x:1 ,'));
    }
}
