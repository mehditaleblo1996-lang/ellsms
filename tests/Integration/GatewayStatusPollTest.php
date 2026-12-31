<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * STEP 50–57 — delivery-status polling: canonical mapping, monotonic transitions, poll limits, and
 * atomic claiming.
 *
 * The mapping and transition rules are exercised directly because they are pure decisions, and the
 * polling pass is exercised against a real HTTP fixture because "did the worker actually ask, and did
 * it write the right thing" is not provable from unit-level reasoning.
 */
final class GatewayStatusPollTest extends IntegrationTestCase
{
    private static $serverProcess = null;
    private static int $port = 0;
    private static string $baseUrl = '';

    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();
        if ((string)getenv('ELLSMS_TEST_DB_HOST') === '' || !function_exists('proc_open')) {
            self::markTestSkipped('needs ELLSMS_TEST_DB_HOST and proc_open()');
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            self::markTestSkipped("Could not allocate a local port: {$errstr}");
        }
        $name = stream_socket_get_name($socket, false);
        self::$port = (int)substr($name, strrpos($name, ':') + 1);
        fclose($socket);
        self::$baseUrl = 'http://127.0.0.1:' . self::$port;

        self::$serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__) . '/fixtures/fake_status_server.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (self::$serverProcess === false) {
            self::markTestSkipped('Could not start the fake status server.');
        }
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $conn = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.2);
            if ($conn) { fclose($conn); return; }
            usleep(50000);
        }
        self::markTestSkipped('Fake status server did not become reachable in time.');
    }

    public static function tearDownAfterClass(): void {
        if (self::$serverProcess !== null) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void {
        parent::setUp();
        putenv('APP_ENV=testing');
        gateway_cache_reset();
    }

    protected function tearDown(): void {
        putenv('SMS_GATEWAY_STATUS_BATCH');
        gateway_cache_reset();
        parent::tearDown();
    }

    /* ================= pure decisions ================= */

    public function testAnUnmappedProviderStatusBecomesFailedAndNeverDelivered(): void {
        $map = gateway_status_mapping_compile(['DELIVRD' => 'delivered', 'UNDELIV' => 'failed']);

        $this->assertSame('delivered', gateway_status_map($map, 'DELIVRD'));
        $this->assertSame('delivered', gateway_status_map($map, 'delivrd'), 'provider casing must not matter');
        $this->assertSame('failed', gateway_status_map($map, 'SOMETHING_NEW'), 'a gateway with a mapping: anything else is failed');
        $this->assertSame('unknown', gateway_status_map([], 'SOMETHING_NEW'), 'a gateway without a mapping: unknown');
        $this->assertSame('unknown', gateway_status_map($map, null));
        $this->assertSame('unknown', gateway_status_map($map, ''));
    }

    public function testATerminalStateIsNeverDowngraded(): void {
        $this->assertFalse(gateway_status_may_transition('delivered', 'sent'), 'a late poll must not undo a delivery');
        $this->assertFalse(gateway_status_may_transition('failed', 'queued'));
        $this->assertFalse(gateway_status_may_transition('delivered', 'unknown'));
        $this->assertTrue(gateway_status_may_transition('sent', 'delivered'));
        $this->assertTrue(gateway_status_may_transition(null, 'queued'));
        $this->assertTrue(gateway_status_may_transition('unknown', 'sent'));
        $this->assertFalse(gateway_status_may_transition('sent', 'unknown'), 'a non-answer must not overwrite a known state');
    }

    /* ================= the polling pass ================= */

    public function testAPollingPassMapsTheProviderStatusOntoTheRow(): void {
        $gatewayId = $this->makeStatusGateway('/status/delivered');
        $itemId = $this->makeSentItem($gatewayId, 'pmid-1');

        $stats = gateway_status_poll_pass();

        $this->assertGreaterThanOrEqual(1, $stats['polled']);
        $row = $this->item($itemId);
        $this->assertSame('delivered', $row['delivery_status']);
        $this->assertNotNull($row['delivered_at'], 'a delivered row must carry a delivery time');
        $this->assertSame(1, (int)$row['delivery_attempts']);
    }

    public function testASecondPassDoesNotDowngradeATerminalRow(): void {
        $gatewayId = $this->makeStatusGateway('/status/delivered');
        $itemId = $this->makeSentItem($gatewayId, 'pmid-2');
        gateway_status_poll_pass();

        // The provider now re-reports an EARLIER state, which real providers do.
        db()->prepare('UPDATE ellsms_sms_gateway_status_connectors SET endpoint_url = ? WHERE gateway_id = ?')
            ->execute([self::$baseUrl . '/status/sent', $gatewayId]);
        db()->prepare('UPDATE ellsms_bulk_items SET delivery_checked_at = NULL WHERE id = ?')->execute([$itemId]);
        gateway_cache_reset();
        gateway_status_poll_pass();

        $this->assertSame('delivered', $this->item($itemId)['delivery_status'], 'a re-report must never undo a delivery');
    }

    public function testAFailedPollLeavesTheDeliveryStateUntouched(): void {
        $gatewayId = $this->makeStatusGateway('/status/error');
        $itemId = $this->makeSentItem($gatewayId, 'pmid-3', 'sent');

        gateway_status_poll_pass();

        $row = $this->item($itemId);
        // "We could not ask" is not "not delivered".
        $this->assertSame('sent', $row['delivery_status']);
        $this->assertSame(1, (int)$row['delivery_attempts'], 'a failed poll still costs an attempt, so it cannot loop forever');
    }

    public function testARowIsNotPolledPastItsAttemptLimit(): void {
        $gatewayId = $this->makeStatusGateway('/status/queued');
        db()->prepare('UPDATE ellsms_sms_gateway_status_connectors SET poll_max_attempts = 2, poll_initial_delay_seconds = 0 WHERE gateway_id = ?')
            ->execute([$gatewayId]);
        gateway_cache_reset();
        $itemId = $this->makeSentItem($gatewayId, 'pmid-4');
        db()->prepare('UPDATE ellsms_bulk_items SET delivery_attempts = 2 WHERE id = ?')->execute([$itemId]);

        $stats = gateway_status_poll_pass();

        $this->assertSame(0, $stats['polled'], 'a message out of attempts must not be asked about again');
        $this->assertSame(2, (int)$this->item($itemId)['delivery_attempts']);
    }

    public function testARowOlderThanTheMaximumAgeIsAbandonedRatherThanPolledForever(): void {
        $gatewayId = $this->makeStatusGateway('/status/queued');
        db()->prepare('UPDATE ellsms_sms_gateway_status_connectors SET poll_max_age_seconds = 60, poll_initial_delay_seconds = 0 WHERE gateway_id = ?')
            ->execute([$gatewayId]);
        gateway_cache_reset();
        $itemId = $this->makeSentItem($gatewayId, 'pmid-5');
        db()->prepare('UPDATE ellsms_bulk_items SET created_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE id = ?')->execute([$itemId]);

        $stats = gateway_status_poll_pass();

        $this->assertSame(0, $stats['polled']);
    }

    public function testAClaimIsAtomicSoTwoPassesCannotPollTheSameRow(): void {
        $gatewayId = $this->makeStatusGateway('/status/queued');
        db()->prepare('UPDATE ellsms_sms_gateway_status_connectors SET poll_initial_delay_seconds = 3600 WHERE gateway_id = ?')
            ->execute([$gatewayId]);
        gateway_cache_reset();
        $connector = gateway_compiled($gatewayId);
        $itemId = $this->makeSentItem($gatewayId, 'pmid-6');

        $first  = gateway_status_claim('bulk_item', $itemId, $connector['status']);
        $second = gateway_status_claim('bulk_item', $itemId, $connector['status']);

        $this->assertTrue($first);
        $this->assertFalse($second, 'the loser of the race must claim nothing, not poll a second time');
    }

    public function testAGatewayWithoutAStatusConnectorIsSkippedRatherThanFailing(): void {
        $gatewayId = $this->makeStatusGateway('/status/delivered');
        db()->prepare('DELETE FROM ellsms_sms_gateway_status_connectors WHERE gateway_id = ?')->execute([$gatewayId]);
        db()->prepare('UPDATE ellsms_sms_gateways SET status_enabled = 0 WHERE id = ?')->execute([$gatewayId]);
        gateway_cache_reset();
        $itemId = $this->makeSentItem($gatewayId, 'pmid-7');

        $stats = gateway_status_poll_pass();

        $this->assertSame(0, $stats['polled'], 'most gateways genuinely have no delivery API — that is not an error');
        $this->assertSame(0, (int)$this->item($itemId)['delivery_attempts']);
    }

    public function testRowsOfAGatewayWithPollingOffOrInactiveDoNotHoldTheQueue(): void {
        putenv('SMS_GATEWAY_STATUS_BATCH=2');
        $off = $this->makeStatusGateway('/status/delivered');
        $inactive = $this->makeStatusGateway('/status/delivered');
        db()->prepare('UPDATE ellsms_sms_gateways SET status_enabled = 0 WHERE id = ?')->execute([$off]);
        db()->prepare("UPDATE ellsms_sms_gateways SET status = 'archived' WHERE id = ?")->execute([$inactive]);
        foreach ([$off, $inactive] as $gatewayId) {
            foreach (['a', 'b'] as $n) {
                $old = $this->makeSentItem($gatewayId, "pmid-old-{$gatewayId}{$n}");
                db()->prepare('UPDATE ellsms_bulk_items SET created_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = ?')->execute([$old]);
            }
        }
        $itemId = $this->makeSentItem($this->makeStatusGateway('/status/delivered'), 'pmid-behind');

        gateway_status_poll_pass();

        $this->assertSame('delivered', $this->item($itemId)['delivery_status'], 'older rows nobody can poll must not take its place');
    }

    /**
     * The due query lists the non-final states (NOT IN cannot use an index): a state added to the ENUM but to
     * neither list would never be polled again, silently.
     */
    public function testThePendingAndTerminalListsCoverEveryStoredDeliveryState(): void {
        $listed = array_merge(...array_map(
            static fn(string $sql): array => explode(',', str_replace("'", '', $sql)),
            [GATEWAY_PENDING_STORED_SQL, GATEWAY_TERMINAL_STORED_SQL]
        ));
        sort($listed);
        foreach (['ellsms_bulk_items', 'ellsms_message_attempts'] as $table) {
            $type = (string)db()->query("SELECT COLUMN_TYPE FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = '{$table}' AND column_name = 'delivery_status'")->fetchColumn();
            preg_match_all("/'([^']+)'/", $type, $m);
            sort($m[1]);
            $this->assertSame($m[1], $listed, $table);
        }
    }

    public function testEveryPendingStateAndARowWithoutAStateIsPolled(): void {
        $gatewayId = $this->makeStatusGateway('/status/delivered');
        $itemIds = [];
        foreach (['accepted', 'queued', 'sent', 'unknown'] as $state) {
            $itemIds[$state] = $this->makeSentItem($gatewayId, 'pmid-state-' . $state, $state);
        }
        $itemIds['none'] = $this->makeSentItem($gatewayId, 'pmid-state-none');
        db()->prepare('UPDATE ellsms_bulk_items SET delivery_status = NULL WHERE id = ?')->execute([$itemIds['none']]);

        gateway_status_poll_pass();

        foreach ($itemIds as $state => $itemId) {
            $this->assertSame('delivered', $this->item($itemId)['delivery_status'], $state);
        }
    }

    /** The oldest send time in the query is the most patient gateway's; the other gateways keep their own. */
    public function testAGatewaysAgeLimitDoesNotApplyToTheOthers(): void {
        $short = $this->makeStatusGateway('/status/delivered');
        $long = $this->makeStatusGateway('/status/delivered');
        $unlimited = $this->makeStatusGateway('/status/delivered');
        $age = db()->prepare('UPDATE ellsms_sms_gateway_status_connectors SET poll_max_age_seconds = ? WHERE gateway_id = ?');
        $age->execute([60, $short]);
        $age->execute([864000, $long]);
        $old = db()->prepare('UPDATE ellsms_bulk_items SET created_at = DATE_SUB(NOW(), INTERVAL ? DAY) WHERE id = ?');
        $shortItem = $this->makeSentItem($short, 'pmid-age-short');
        $longItem = $this->makeSentItem($long, 'pmid-age-long');
        $unlimitedItem = $this->makeSentItem($unlimited, 'pmid-age-unlimited');
        $old->execute([2, $shortItem]);
        $old->execute([2, $longItem]);
        $old->execute([30, $unlimitedItem]);
        gateway_cache_reset();

        gateway_status_poll_pass();
        $this->assertSame('sent', $this->item($shortItem)['delivery_status']);
        $this->assertSame('delivered', $this->item($longItem)['delivery_status']);
        $this->assertSame('sent', $this->item($unlimitedItem)['delivery_status'], 'older than every limit');

        $age->execute([0, $unlimited]);
        gateway_cache_reset();
        gateway_status_poll_pass();
        $this->assertSame('delivered', $this->item($unlimitedItem)['delivery_status'], '0 = no age limit');
        $this->assertSame('sent', $this->item($shortItem)['delivery_status']);
    }

    /* ================= draining a full queue ================= */

    public function testADrainKeepsPassingUntilTheQueueIsEmpty(): void {
        putenv('SMS_GATEWAY_STATUS_BATCH=2');
        $gatewayId = $this->makeStatusGateway('/status/delivered');
        $ids = array_map(fn(int $i): int => $this->makeSentItem($gatewayId, "pmid-drain-{$i}"), range(1, 5));

        $stats = gateway_status_drain(10, 30.0);

        $this->assertSame(3, $stats['passes'], '2 + 2 + 1: the pass that is not full is the last');
        $this->assertSame(5, $stats['polled']);
        foreach ($ids as $id) {
            $this->assertSame('delivered', $this->item($id)['delivery_status']);
        }
    }

    public function testADrainStopsAtItsPassLimitItsTimeBudgetAndASignal(): void {
        putenv('SMS_GATEWAY_STATUS_BATCH=1');
        $gatewayId = $this->makeStatusGateway('/status/delivered');
        foreach (range(1, 6) as $i) $this->makeSentItem($gatewayId, "pmid-limit-{$i}");

        $this->assertSame(2, gateway_status_drain(2, 30.0)['passes']);
        $this->assertSame(1, gateway_status_drain(10, 0.0)['passes']);
        $this->assertSame(1, gateway_status_drain(10, 30.0, static fn(): bool => true)['passes']);
    }

    public function testADrainAsksAboutAMessageOnceEvenWithoutAPollDelay(): void {
        putenv('SMS_GATEWAY_STATUS_BATCH=2');
        $gatewayId = $this->makeStatusGateway('/status/queued'); // delay 0, never final: always due again
        $ids = [$this->makeSentItem($gatewayId, 'pmid-once-1'), $this->makeSentItem($gatewayId, 'pmid-once-2')];

        $stats = gateway_status_drain(10, 30.0);

        $this->assertSame(2, $stats['polled']);
        foreach ($ids as $id) {
            $this->assertSame(1, (int)$this->item($id)['delivery_attempts'], 'one tick must not use up the attempt limit');
        }
    }

    public function testADrainDoesNotKeepAskingAProviderThatIsDown(): void {
        putenv('SMS_GATEWAY_STATUS_BATCH=1');
        $gatewayId = $this->makeStatusGateway('/status/error');
        foreach (range(1, 4) as $i) $this->makeSentItem($gatewayId, "pmid-down-{$i}");

        $stats = gateway_status_drain(10, 30.0);

        $this->assertSame(1, $stats['passes']);
        $this->assertSame(1, $stats['failed']);
    }

    /* ================= fixtures ================= */

    /* ================= backoff, reopen, PishgamRayan (2026_11_16_pishgamrayan_status_sent.sql) ================= */

    public function testTheWaitBetweenChecksDoublesUpToTheBackoffCap(): void {
        $noBackoff = ['poll_initial_delay_seconds' => 120, 'poll_backoff_max_seconds' => 0];
        $this->assertSame(120, gateway_status_poll_gap($noBackoff, 7), 'without a cap every wait is the delay, as before');
        $status = ['poll_initial_delay_seconds' => 120, 'poll_backoff_max_seconds' => 3600];
        $this->assertSame([120, 120, 240, 480, 960, 1920, 3600, 3600], array_map(static fn(int $a) => gateway_status_poll_gap($status, $a), [0, 1, 2, 3, 4, 5, 6, 60]));
    }

    public function testABackedOffRowWaitsItsLongerGapBeforeTheNextCheck(): void {
        $gatewayId = $this->makeStatusGateway('/status/sent');
        db()->prepare('UPDATE ellsms_sms_gateway_status_connectors SET poll_initial_delay_seconds = 120, poll_max_attempts = 0, poll_backoff_max_seconds = 3600 WHERE gateway_id = ?')
            ->execute([$gatewayId]);
        gateway_cache_reset();
        $itemId = $this->makeSentItem($gatewayId, 'pmid-backoff');
        // Checked 3 times, last 5 minutes ago: the next check is due 8 minutes (120·2²) after the last.
        db()->prepare('UPDATE ellsms_bulk_items SET delivery_attempts = 3, delivery_checked_at = DATE_SUB(NOW(), INTERVAL 300 SECOND) WHERE id = ?')->execute([$itemId]);
        gateway_status_poll_pass();
        $this->assertSame(3, (int)$this->item($itemId)['delivery_attempts'], 'not due yet: 300 s < 480 s');

        db()->prepare('UPDATE ellsms_bulk_items SET delivery_checked_at = DATE_SUB(NOW(), INTERVAL 500 SECOND) WHERE id = ?')->execute([$itemId]);
        gateway_status_poll_pass();
        $this->assertSame(4, (int)$this->item($itemId)['delivery_attempts'], 'due after 480 s');
    }

    public function testReopenSetsRowsTheOldMappingClosedBackToTheNewStateAndAPollThenDeliversThem(): void {
        $gatewayId = $this->makeStatusGateway('/status/delivered');
        $closed = $this->makeSentItem($gatewayId, 'pmid-reopen', 'failed');
        $delivered = $this->makeSentItem($gatewayId, 'pmid-kept', 'delivered');
        $otherCode = $this->makeSentItem($gatewayId, 'pmid-other', 'failed');
        db()->prepare("UPDATE ellsms_bulk_items SET provider_status = 'UNDELIV' WHERE id IN (?, ?)")->execute([$closed, $delivered]);
        db()->prepare("UPDATE ellsms_bulk_items SET provider_status = 'REJECTD' WHERE id = ?")->execute([$otherCode]);

        // The mapping now says UNDELIV is not final.
        db()->prepare('UPDATE ellsms_sms_gateway_status_connectors SET status_mapping_json = ? WHERE gateway_id = ?')
            ->execute([json_encode(['DELIVRD' => 'delivered', 'UNDELIV' => 'sent', 'REJECTD' => 'failed']), $gatewayId]);
        db()->prepare('UPDATE ellsms_sms_gateways SET config_version = config_version + 1 WHERE id = ?')->execute([$gatewayId]);
        gateway_cache_reset();

        $dry = gateway_status_reopen($gatewayId, false, 100);
        $this->assertSame(1, $dry['bulk_item']);
        $this->assertSame('failed', $this->item($closed)['delivery_status'], 'a dry run changes nothing');

        $applied = gateway_status_reopen($gatewayId, true, 100);
        $this->assertSame(1, $applied['bulk_item']);
        $this->assertSame('sent', $this->item($closed)['delivery_status']);
        $this->assertSame('delivered', $this->item($delivered)['delivery_status']);
        $this->assertSame('failed', $this->item($otherCode)['delivery_status'], 'a code that is still final stays failed');
        $this->assertSame(0, gateway_status_reopen($gatewayId, true, 100)['bulk_item'], 'a rerun finds nothing');

        gateway_status_poll_pass();
        $this->assertSame('delivered', $this->item($closed)['delivery_status'], 'a reopened row can now be delivered');
        $this->assertSame('DELIVRD', $this->item($closed)['provider_status']);
    }

    public function testPishgamRayanTreatsEveryCodeButTenAsSentAndBacksOff(): void {
        $row = db()->query("SELECT sc.status_mapping_json, sc.poll_max_attempts, sc.poll_max_age_seconds, sc.poll_backoff_max_seconds, g.id
                            FROM ellsms_sms_gateway_status_connectors sc JOIN ellsms_sms_gateways g ON g.id = sc.gateway_id
                            WHERE g.code = 'pishgamrayan'")->fetch();
        $this->assertNotFalse($row, 'seeded by 2026_10_04_pishgamrayan_gateway.sql');
        $map = gateway_status_mapping_compile(json_decode((string)$row['status_mapping_json'], true));
        foreach (['-1', '0', '1', '2', '3', '4', '5', '13'] as $code) {
            $this->assertSame('sent', gateway_status_map($map, $code), "code {$code}");
        }
        $this->assertSame('delivered', gateway_status_map($map, '10'));
        $this->assertSame(0, (int)$row['poll_max_attempts']);
        $this->assertSame(172800, (int)$row['poll_max_age_seconds']);
        $this->assertSame(3600, (int)$row['poll_backoff_max_seconds']);

        $this->assertSame('4 — نرسیده به گوشی', gateway_provider_status_label((int)$row['id'], '4'));
        $this->assertSame('77', gateway_provider_status_label((int)$row['id'], '77'), 'an unknown code shows as is');
        $this->assertSame('', gateway_provider_status_label((int)$row['id'], null));
    }

    private function makeStatusGateway(string $path): int {
        $db = db();
        $code = 'st_' . bin2hex(random_bytes(4));
        $db->prepare("INSERT INTO ellsms_sms_gateways (code, name, status, send_mode, send_enabled, status_enabled, config_version)
                      VALUES (?,?, 'active','batch',1,1,1)")->execute([$code, $code]);
        $gatewayId = (int)$db->lastInsertId();

        $db->prepare("INSERT INTO ellsms_sms_gateway_send_connectors (gateway_id, endpoint_url, success_rule_json) VALUES (?,?,?)")
           ->execute([$gatewayId, self::$baseUrl . '/send', json_encode(['http' => ['min' => 200, 'max' => 299], 'require_json' => true, 'rules' => []])]);

        $db->prepare(
            "INSERT INTO ellsms_sms_gateway_status_connectors
               (gateway_id, endpoint_url, http_method, response_mapping_json, status_mapping_json,
                poll_initial_delay_seconds, poll_max_attempts, poll_max_age_seconds)
             VALUES (?,?, 'GET', ?, ?, 0, 6, 86400)"
        )->execute([
            $gatewayId, self::$baseUrl . $path,
            json_encode(['provider_status' => 'status', 'delivered_at' => 'delivered_at']),
            json_encode(['DELIVRD' => 'delivered', 'UNDELIV' => 'failed', 'ENROUTE' => 'queued', 'ACCEPTD' => 'sent']),
        ]);

        $db->prepare(
            "INSERT INTO ellsms_sms_gateway_parameters (gateway_id, connector, location, scope, param_key, value_type, value, data_type, status, active_slot)
             VALUES (?, 'status', 'query', 'gateway', 'id', 'variable', 'provider_message_id', 'string', 'active', ?)"
        )->execute([$gatewayId, "{$gatewayId}:status:query:gateway::id"]);

        gateway_cache_reset();
        return $gatewayId;
    }

    private function makeSentItem(int $gatewayId, string $providerMessageId, string $deliveryStatus = 'sent'): int {
        $db = db();
        $userId = $this->makeUser();
        $db->prepare("INSERT INTO ellsms_bulk_jobs (user_id, type, title, originator, status, total_rows) VALUES (?, 'p2p', 'status test', '5000', 'done', 1)")
           ->execute([$userId]);
        $jobId = (int)$db->lastInsertId();

        $db->prepare(
            "INSERT INTO ellsms_bulk_items (job_id, mobile, content, status, gateway_id, gateway_config_version, provider_message_id, delivery_status)
             VALUES (?, '989121234567', 'x', 'sent', ?, 1, ?, ?)"
        )->execute([$jobId, $gatewayId, $providerMessageId, $deliveryStatus]);
        return (int)$db->lastInsertId();
    }

    private function item(int $itemId): array {
        $st = db()->prepare('SELECT * FROM ellsms_bulk_items WHERE id = ?');
        $st->execute([$itemId]);
        return $st->fetch() ?: [];
    }
}
