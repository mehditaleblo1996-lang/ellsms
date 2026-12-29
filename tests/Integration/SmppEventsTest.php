<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * Receipts and received messages in ellsms_smpp_events, without a bridge: most receipts of a shared SMSC
 * account belong to somebody else, and must neither hold up ours nor stay in the table
 * (docs/smpp-gateway.md §Shared accounts and foreign receipts).
 */
final class SmppEventsTest extends IntegrationTestCase
{
    private int $gatewayId;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        db()->exec('DELETE FROM ellsms_smpp_events');
        $this->userId = $this->makeUser();
        $this->gatewayId = $this->gateway();
    }

    private function gateway(): int
    {
        db()->prepare("INSERT INTO ellsms_sms_gateways (code, protocol, name, status, send_mode, send_enabled, status_enabled, is_default, config_version) VALUES (?, 'smpp', 'ev', 'active', 'batch', 1, 0, 0, 1)")
            ->execute(['smpp_ev_' . bin2hex(random_bytes(4))]);
        return (int)db()->lastInsertId();
    }

    private function message(string $providerId): int
    {
        db()->prepare("INSERT INTO ellsms_message_attempts (user_id, reference_type, reference_id, error_code, status, gateway_id, destination, originator, content, provider_message_id, delivery_status)
                       VALUES (?, 'direct_send', ?, '', 'accepted', ?, '989121112233', '5000', 'x', ?, 'sent')")
            ->execute([$this->userId, bin2hex(random_bytes(6)), $this->gatewayId, $providerId]);
        return (int)db()->lastInsertId();
    }

    private function event(?string $messageId, string $age = '0 SECOND', string $stat = 'DELIVRD', string $type = 'dlr', string $text = ''): int
    {
        db()->prepare("INSERT INTO ellsms_smpp_events (gateway_id, event_type, message_id, dlr_stat, source, destination, content, received_at, created_at)
                       VALUES (?, ?, ?, ?, '989121112233', '5000', ?, NOW() - INTERVAL {$age}, NOW() - INTERVAL {$age})")
            ->execute([$this->gatewayId, $type, $messageId, $type === 'dlr' ? $stat : null, $text]);
        return (int)db()->lastInsertId();
    }

    private function eventRow(int $id): array|false
    {
        return db()->query('SELECT * FROM ellsms_smpp_events WHERE id = ' . $id)->fetch();
    }

    private function state(int $attemptId): string
    {
        return (string)db()->query('SELECT delivery_status FROM ellsms_message_attempts WHERE id = ' . $attemptId)->fetchColumn();
    }

    public function testOldForeignReceiptsAreGivenUpAtOnceAndDoNotHoldUpOurs(): void
    {
        for ($i = 0; $i < 10; $i++) $foreign = $this->event('ABC' . $i, '30 DAY');
        $ours = $this->message('CD3560D');
        $this->event('cd3560d', '1 DAY'); // the case differs, as SQL compared it before

        $first = smpp_events_process_pass(10);
        $this->assertSame(10, $first['unmatched'], json_encode($first));
        $this->assertSame('unmatched', $this->eventRow($foreign)['result']);
        $this->assertSame(1, smpp_events_process_pass(10)['updated']);
        $this->assertSame('delivered', $this->state($ours));
    }

    public function testAReceiptIsMatchedAcrossHexAndDecimalAndOnlyOnItsOwnGateway(): void
    {
        $ours = $this->message('33AE36141E');
        $this->event((string)hexdec('33AE36141E'), '0 SECOND', 'REJECTD');
        $own = $this->gatewayId;
        $this->gatewayId = $this->gateway();
        $other = $this->message('33AE36141E');
        $this->gatewayId = $own;

        $this->assertSame(1, smpp_events_process_pass()['updated']);
        $this->assertSame('rejected', $this->state($ours));
        $this->assertSame('sent', $this->state($other));
    }

    public function testAFreshReceiptWaitsForItsSendToBeRecorded(): void
    {
        $id = $this->event('EE01');
        $this->assertSame(1, smpp_events_process_pass()['retry']);
        $this->assertSame(0, smpp_events_process_pass()['selected'], 'not due again yet');
        $ours = $this->message('EE01');
        db()->exec("UPDATE ellsms_smpp_events SET created_at = NOW() - INTERVAL 20 SECOND WHERE id = {$id}");
        $this->assertSame(1, smpp_events_process_pass()['updated']);
        $this->assertSame('delivered', $this->state($ours));
    }

    public function testTheDrainWorksOffAFullQueue(): void
    {
        for ($i = 0; $i < 25; $i++) $this->event('F' . $i, '2 DAY');
        $this->assertSame(10, smpp_events_drain(0.0, null, 10)['unmatched'], 'no budget: one batch');
        $this->assertSame(15, smpp_events_drain(10.0, null, 10)['unmatched']);
    }

    public function testAnOldReceivedMessageIsKeptButNotDelivered(): void
    {
        $count = fn(): int => (int)db()->query('SELECT COUNT(*) FROM ellsms_inbound_messages')->fetchColumn();
        $before = $count();
        $old = $this->event(null, '10 DAY', '', 'mo', 'old');
        $this->event(null, '1 MINUTE', '', 'mo', 'new');
        $stats = smpp_events_process_pass();
        $this->assertSame([1, 1], [$stats['mo_stored'], $stats['mo_stale']]);
        $this->assertSame($before + 1, $count());

        db()->exec('UPDATE ellsms_smpp_events SET processed_at = NOW() - INTERVAL 30 DAY');
        smpp_events_prune(2);
        $this->assertSame('old', $this->eventRow($old)['content'], 'retention never deletes it');
    }

    public function testPruneDeletesOnlyOldProcessedEvents(): void
    {
        $waiting = $this->event('A1', '30 DAY');
        $done = array_map(fn(int $i): int => $this->event('B' . $i, '30 DAY'), range(1, 7));
        $recent = $this->event('C1', '30 DAY');
        db()->exec("UPDATE ellsms_smpp_events SET processed_at = NOW() - INTERVAL 3 DAY, result = 'unmatched' WHERE id BETWEEN {$done[0]} AND {$done[6]}");
        db()->exec("UPDATE ellsms_smpp_events SET processed_at = NOW() - INTERVAL 1 DAY, result = 'updated' WHERE id = {$recent}");
        $this->assertSame(7, smpp_events_prune(2, 10.0, 3));
        $this->assertNotFalse($this->eventRow($waiting));
        $this->assertNotFalse($this->eventRow($recent));
    }

    /** The swap is DDL, which commits: this test cleans up after itself. */
    public function testTheBacklogIsSwappedOutAppliedAndDropped(): void
    {
        $ours = $this->message('BB77');
        for ($i = 0; $i < 7; $i++) $this->event('BBF' . $i, '20 DAY');
        $this->event('BB77', '20 DAY');
        $mo = $this->event(null, '20 DAY', '', 'mo', 'kept');
        $last = $this->event('BBZ', '20 DAY');
        try {
            smpp_backlog_start();
            $this->assertSame(0, (int)db()->query('SELECT COUNT(*) FROM ellsms_smpp_events')->fetchColumn());
            $this->assertGreaterThan($last, $this->event('BBNEW'), 'event ids go on upwards');
            try {
                smpp_backlog_start();
                $this->fail('a second swap must be refused');
            } catch (\RuntimeException) {
            }
            $this->assertSame(0, smpp_backlog_run(0.0)['scanned']);
            try {
                smpp_backlog_drop();
                $this->fail('an unfinished table must not be dropped');
            } catch (\RuntimeException) {
            }
            $stats = smpp_backlog_run(30.0, null, 3);
            $this->assertSame(['scanned' => 10, 'ours' => 1, 'updated' => 1, 'foreign' => 8, 'mo_kept' => 1, 'failed' => 0], $stats);
            $this->assertSame('delivered', $this->state($ours));
            $this->assertSame(['stale_mo', 'kept'], [$this->eventRow($mo)['result'], $this->eventRow($mo)['content']]);
            smpp_backlog_drop();
            $this->assertFalse(smpp_backlog_state()['exists']);
        } finally {
            db()->exec('DROP TABLE IF EXISTS ' . SMPP_BACKLOG_TABLE);
            db()->exec('DELETE FROM ellsms_smpp_events');
            db()->exec("DELETE FROM ellsms_settings WHERE skey = 'smpp_backlog_cursor'");
            db()->exec("DELETE FROM ellsms_message_attempts WHERE user_id = {$this->userId}");
            db()->exec("DELETE FROM ellsms_sms_gateways WHERE id = {$this->gatewayId}");
            db()->exec("DELETE FROM ellsms_meta WHERE user_id = {$this->userId}");
            db()->exec("DELETE FROM user_ WHERE id = {$this->userId}");
            if (!db()->inTransaction()) db()->beginTransaction();
        }
    }
}
