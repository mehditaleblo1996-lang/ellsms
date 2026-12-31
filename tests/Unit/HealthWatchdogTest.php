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
        unset($GLOBALS['__health_watchdog_http'], $GLOBALS['__health_watchdog_telegram'], $GLOBALS['__health_watchdog_telegram_call']);
        putenv('HEALTH_WATCHDOG_STATE_DIR');
    }

    public function testFailureIsAnnouncedAfterConfirmationThenRepeatsThenRecovers(): void
    {
        $fail = \health_watchdog_fail('db_connect', 'critical', 'اتصال به دیتابیس برقرار نیست', 'refused');
        [$s, $m] = \health_watchdog_evaluate([], [$fail], 1000, $this->cfg());
        $this->assertSame([], $m, 'one failed pass is not an incident yet');

        [$s, $m] = \health_watchdog_evaluate($s, [$fail], 1060, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringContainsString('⛔ اتصال به دیتابیس برقرار نیست', $m[0]['text']);
        $this->assertStringContainsString('srv', $m[0]['text']);

        [$s, $m] = \health_watchdog_evaluate($s, [$fail], 1200, $this->cfg());
        $this->assertSame([], $m, 'no repeat before the critical interval');

        [$s, $m] = \health_watchdog_evaluate($s, [$fail], 1361, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringContainsString('هنوز برقرار است', $m[0]['text']);

        // A check that did not run (database down) keeps its state.
        [$s, $m] = \health_watchdog_evaluate($s, [], 1400, $this->cfg());
        $this->assertArrayHasKey('db_connect', $s);

        [$s, $m] = \health_watchdog_evaluate($s, [\health_watchdog_ok('db_connect', 'x')], 1600, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringContainsString('✅ برطرف شد: اتصال به دیتابیس برقرار نیست', $m[0]['text']);
        $this->assertStringContainsString('10 دقیقه', $m[0]['text']);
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
        $this->assertStringStartsWith('🚨', $m[0]['text']);
    }

    public function testEscalationIsSentAtOnce(): void
    {
        $warn = \health_watchdog_fail('disk:db:/', 'warning', 'دیسک رو به اتمام', '82%');
        [$s] = \health_watchdog_evaluate([], [$warn], 1, $this->cfg());
        [$s, $m] = \health_watchdog_evaluate($s, [$warn], 2, $this->cfg());
        $this->assertCount(1, $m);
        [$s, $m] = \health_watchdog_evaluate($s, [\health_watchdog_fail('disk:db:/', 'critical', 'دیسک رو به اتمام', '93%')], 3, $this->cfg());
        $this->assertCount(1, $m);
        $this->assertStringStartsWith('⛔', $m[0]['text']);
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
        putenv('HEALTH_WATCHDOG_STATE_DIR=' . sys_get_temp_dir() . '/hw-test-' . bin2hex(random_bytes(4)));
        $cfg = \health_watchdog_config();
        $cfg['telegram_poll'] = false;
        $cfg['disabled'] = ['database', 'disk', 'workers', 'clock'];
        $cfg['tcp_targets'] = [];
        $cfg['http_targets'] = ['app' => 'http://app/health'];
        $cfg['confirm'] = 1;
        $runtime = ['incidents' => [], 'outbox' => [], 'telegram' => ['token' => 't', 'chat' => 'c']];

        \health_watchdog_pass($runtime, $cfg);
        $this->assertSame([], $sent);
        $this->assertCount(1, $runtime['outbox'], 'the app alert is kept for later; Telegram being unreachable is not an alert of its own');

        $up = true;
        $GLOBALS['__health_watchdog_http'] = static fn(): array => ['status' => 200, 'error' => '', 'body' => '{}'];
        \health_watchdog_pass($runtime, $cfg);
        $this->assertSame([], $runtime['outbox']);
        $this->assertCount(2, $sent, 'the held alert, then its recovery');
        $this->assertStringContainsString('«app»', $sent[0]);
        $this->assertStringContainsString('✅', $sent[1]);
        $this->assertStringNotContainsString('تلگرام', implode("\n", $sent));
    }

    public function testClockDriftIsReportedByItsSizeAndASilentTimeServerIsNot(): void
    {
        $cfg = ['ntp_servers' => ['a', 'b'], 'network_timeout' => 1, 'clock_warn_seconds' => 2, 'clock_critical_seconds' => 30];
        $check = static function (?float $offset) use ($cfg): array {
            // The first server never answers; the second one is used.
            $GLOBALS['__health_watchdog_ntp'] = static fn(string $server): ?float => $server === 'b' ? $offset : null;
            return \health_watchdog_check_clock(null, $cfg);
        };
        $this->assertTrue($check(-0.4)[0]['ok']);
        $this->assertSame('warning', $check(3.0)[0]['severity']);
        $this->assertStringContainsString('3.0 ثانیه از ساعت جهانی جلو', $check(3.0)[0]['detail']);
        $this->assertSame('critical', $check(-95.0)[0]['severity']);
        $this->assertStringContainsString('عقب', $check(-95.0)[0]['detail']);
        $this->assertSame([], $check(null), 'no answer: neither an alert nor a recovery');
        unset($GLOBALS['__health_watchdog_ntp']);
    }

    public function testNtpReplyIsParsedAndUnusableOnesAreRefused(): void
    {
        $nonce = 'abcdefgh';
        $time = 1767225600.0; // the server's time; ours is 5 s ahead, with 0.2 s on the way
        $stamp = pack('NN', (int)$time + 2208988800, 0);
        $reply = static fn(int $flags, int $stratum, string $echo): string
            => chr($flags) . chr($stratum) . str_repeat("\0", 22) . $echo . $stamp . $stamp;
        $parse = static fn(string $raw): ?float => \health_watchdog_ntp_parse($raw, $nonce, $time + 4.9, $time + 5.1);
        $this->assertEqualsWithDelta(5.0, $parse($reply(0x24, 2, $nonce)), 0.001);
        $this->assertNull($parse($reply(0x24, 2, 'xxxxxxxx')), 'an answer to someone else');
        $this->assertNull($parse($reply(0xE4, 2, $nonce)), 'a server that is not synchronized itself');
        $this->assertNull($parse($reply(0x24, 0, $nonce)), 'kiss of death');
        $this->assertNull($parse('short'));
    }

    public function testAcknowledgedIncidentStopsRepeatingUntilItEscalatesOrRecovers(): void
    {
        $fail = \health_watchdog_fail('queue:bulk', 'warning', 'صف ارسال انبوه جلو نمی‌رود', 'd');
        [$s, $m] = \health_watchdog_evaluate([], [$fail], 0, $this->cfg());
        [$s, $m] = \health_watchdog_evaluate($s, [$fail], 60, $this->cfg());
        $id = $m[0]['ack'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $id);

        $this->assertNull(\health_watchdog_apply_ack($s, 'aaaaaaaaaaaa'));
        $this->assertSame('صف ارسال انبوه جلو نمی‌رود', \health_watchdog_apply_ack($s, $id));

        [$s, $m] = \health_watchdog_evaluate($s, [$fail], 60 + 5000, $this->cfg());
        $this->assertSame([], $m, 'acknowledged: no repeat');

        [$s, $m] = \health_watchdog_evaluate($s, [\health_watchdog_fail('queue:bulk', 'critical', 'صف ارسال انبوه جلو نمی‌رود', 'd')], 5100, $this->cfg());
        $this->assertCount(1, $m, 'escalation is announced despite the acknowledgement');
        $this->assertSame($id, $m[0]['ack']);
        $this->assertFalse($s['queue:bulk']['acked']);

        [, $m] = \health_watchdog_evaluate($s, [\health_watchdog_ok('queue:bulk', 'x')], 5200, $this->cfg());
        $this->assertStringStartsWith('✅', $m[0]['text']);
        $this->assertNull($m[0]['ack']);
    }

    public function testButtonPressesAreAcceptedOnlyFromTheAlertChatAndThroughTheWebhookSecret(): void
    {
        $calls = [];
        $GLOBALS['__health_watchdog_telegram_call'] = static function (string $method, array $fields) use (&$calls) {
            $calls[] = $method;
            return true;
        };
        $cb = ['id' => '1', 'data' => 'hwack:0123456789ab', 'from' => ['first_name' => 'Ali', 'username' => 'ali'],
            'message' => ['message_id' => 7, 'chat' => ['id' => -100]]];
        $this->assertSame(['0123456789ab', 'Ali @ali'], \health_watchdog_handle_callback($cb, 't', '-100'));
        $this->assertSame(['answerCallbackQuery', 'editMessageReplyMarkup'], $calls);
        $this->assertNull(\health_watchdog_handle_callback($cb, 't', '-999'), 'another chat');
        $this->assertNull(\health_watchdog_handle_callback(['data' => 'hwack:seen'] + $cb, 't', '-100'));

        $dir = sys_get_temp_dir() . '/hw-test-' . bin2hex(random_bytes(4));
        putenv('HEALTH_WATCHDOG_STATE_DIR=' . $dir);
        \health_watchdog_save_webhook_cache(['token' => 't', 'chat' => '-100', 'webhook_secret' => 's3cret']);
        $this->assertFalse(\health_watchdog_webhook_callback(['message' => ['text' => '/invoice']], 's3cret'), 'not ours: the page goes on');
        $this->assertTrue(\health_watchdog_webhook_callback(['callback_query' => $cb], 'wrong'));
        $this->assertSame([], glob($dir . '/acks/*'));
        $this->assertTrue(\health_watchdog_webhook_callback(['callback_query' => $cb], 's3cret'));
        $this->assertFileExists($dir . '/acks/0123456789ab');

        $runtime = ['telegram' => ['token' => '', 'chat' => '-100']];
        $this->assertSame([['0123456789ab', 'Ali @ali']], \health_watchdog_collect_acks($runtime, ['telegram_poll' => false]));
        $this->assertSame([], glob($dir . '/acks/*'), 'consumed');
    }

    public function testNamedLists(): void
    {
        $this->assertSame(['db' => 'http://10.0.0.5:9100/metrics', 'x:1' => 'x:1'],
            \health_watchdog_named_list(' db = http://10.0.0.5:9100/metrics , x:1 ,'));
    }

    public function testServerPressureFromProcAndNodeExporter(): void
    {
        $cfg = \health_watchdog_config();
        $dir = sys_get_temp_dir() . '/hw-proc-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/cpuinfo", "processor\t: 0\nmodel name : x\nprocessor\t: 1\n");
        file_put_contents("$dir/loadavg", "1.00 0.5 0.2 1/200 99\n");
        file_put_contents("$dir/meminfo", "MemTotal:       1000000 kB\nMemFree: 1 kB\nMemAvailable:    500000 kB\n");
        $this->assertSame([true, true], array_column(\health_watchdog_check_local_load($cfg, $dir), 'ok'));
        file_put_contents("$dir/loadavg", "4.20 0.5 0.2 1/200 99\n");
        file_put_contents("$dir/meminfo", "MemTotal:       1000000 kB\nMemAvailable:    80000 kB\n");
        $this->assertSame(['load:cpu:server' => 'critical', 'load:memory:server' => 'warning'],
            array_column(\health_watchdog_check_local_load($cfg, $dir), 'severity', 'key'));
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);

        $node = "node_cpu_seconds_total{cpu=\"0\",mode=\"idle\"} 1\nnode_cpu_seconds_total{cpu=\"0\",mode=\"user\"} 1\n"
            . "node_cpu_seconds_total{cpu=\"1\",mode=\"idle\"} 1\nnode_load1 1.9\nnode_load15 9\n"
            . "node_memory_MemTotal_bytes 1.6e+10\nnode_memory_MemAvailable_bytes 8e+09\n";
        $this->assertSame(['load:cpu:db' => 'warning', 'load:memory:db' => null],
            array_column(\health_watchdog_remote_load('db', $node, $cfg), 'severity', 'key'));
        $this->assertSame([], \health_watchdog_remote_load('db', 'something_else 1', $cfg), 'metrics that are missing are not reported');
    }

    private static function slowCustomer(int $key, array $over = []): array
    {
        return $over + ['kind' => 'read', 'organization_id' => 1, 'api_key_id' => $key, 'user_id' => 0, 'n' => 100, 'slow' => 40, 'very_slow' => 0,
            'gave_up' => 0, 'p50' => 300, 'p95' => 1800, 'slow_upstream' => 40, 'slow_route' => '/api/v1/messages/{id}/state'];
    }

    /** @return array<string, array> results by key */
    private function slowCheck(array $answer, array $incidents = [], array $limits = []): array
    {
        putenv('API_MONITOR_ENABLED=1');
        $GLOBALS['__api_monitor_slow'] = static fn(): array => $answer;
        try {
            $cfg = \health_watchdog_config();
            $cfg['customer_slow'] = $limits + $cfg['customer_slow'];
            return array_column(\health_watchdog_check_slow_customers(null, $incidents, $cfg), null, 'key');
        } finally {
            putenv('API_MONITOR_ENABLED');
            unset($GLOBALS['__api_monitor_slow']);
        }
    }

    public function testACustomerWhoseMessageApiIsSlowIsReportedAndRecovers(): void
    {
        $healthy = ['state' => 'ok', 'collector' => ['state' => 'healthy']];
        $this->assertSame([], \health_watchdog_check_slow_customers(null, [], \health_watchdog_config()), 'nothing without the API monitor');

        $results = $this->slowCheck($healthy + ['customers' => [
            self::slowCustomer(11),
            self::slowCustomer(12, ['kind' => 'send', 'very_slow' => 30, 'slow_upstream' => 2, 'gave_up' => 3]),
            self::slowCustomer(0, ['user_id' => 5]),
            self::slowCustomer(0),
        ]]);
        $this->assertSame(['slow:monitor' => null, 'slow:many' => null, 'slow:read:key:11' => 'warning', 'slow:send:key:12' => 'critical',
            'slow:read:user:5' => 'warning', 'slow:read:unknown' => 'warning'], array_column($results, 'severity', 'key'));
        $this->assertSame('استعلام وضعیت پیام کند است: کلید 11', $results['slow:read:key:11']['title']);
        $this->assertStringContainsString('40 از 100 درخواست', $results['slow:read:key:11']['detail']);
        $this->assertStringContainsString('در سرور ما گذشته', $results['slow:read:key:11']['detail']);
        $this->assertStringContainsString('اینترنت مشتری', $results['slow:send:key:12']['detail']);
        $this->assertStringContainsString('3 بار پیش از رسیدن جواب', $results['slow:send:key:12']['detail']);

        // Two passes announce it, the first fast one closes it.
        $cfg = ['confirm' => 2, 'repeat' => ['warning' => 1800, 'critical' => 300, 'emergency' => 120]];
        $one = $healthy + ['customers' => [self::slowCustomer(11)]];
        [$state, $messages] = \health_watchdog_evaluate([], $this->slowCheck($one), 1000, $cfg);
        $this->assertSame([], $messages);
        [$state, $messages] = \health_watchdog_evaluate($state, $this->slowCheck($one, $state), 1060, $cfg);
        $this->assertCount(1, $messages);
        [$state, $messages] = \health_watchdog_evaluate($state, $this->slowCheck($healthy + ['customers' => []], $state), 1120, $cfg);
        $this->assertStringContainsString('برطرف شد: استعلام وضعیت پیام کند است: کلید 11', $messages[0]['text']);
        $this->assertSame([], $state);
    }

    public function testManySlowCustomersAreOneMessageAndAKindCanBeSwitchedOff(): void
    {
        $healthy = ['state' => 'ok', 'collector' => ['state' => 'healthy']];
        $customers = array_map(static fn(int $k): array => self::slowCustomer($k), range(1, 6));
        $open = ['slow:read:key:1' => ['title' => 'a'], 'slow:read:key:99' => ['title' => 'b'], 'disk:app' => ['title' => 'c']];
        $results = $this->slowCheck($healthy + ['customers' => $customers], $open);
        $this->assertSame(['slow:monitor' => true, 'slow:many' => false, 'slow:read:key:99' => true], array_column($results, 'ok', 'key'));
        $this->assertStringContainsString('6 مشتری', $results['slow:many']['title']);
        $this->assertStringContainsString('کلید 6: 40 از 100', $results['slow:many']['detail']);

        $results = $this->slowCheck($healthy + ['customers' => $customers], [], ['read_ms' => 0]);
        $this->assertSame(['slow:monitor', 'slow:many'], array_keys($results));
    }

    public function testABlindMonitorIsReportedAndClosesNoIncident(): void
    {
        $open = ['slow:read:key:1' => ['title' => 'a']];
        foreach ([['state' => 'unavailable'], ['state' => 'outdated'], ['state' => 'ok', 'collector' => ['state' => 'disconnected'], 'customers' => []]] as $answer) {
            $this->assertSame(['slow:monitor' => 'warning'], array_column($this->slowCheck($answer, $open), 'severity', 'key'));
        }
        $this->assertSame([], $this->slowCheck(['state' => 'ok', 'collector' => ['state' => 'catching_up'], 'customers' => []], $open));
    }
}
