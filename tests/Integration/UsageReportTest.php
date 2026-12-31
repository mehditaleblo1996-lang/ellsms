<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;

require_once dirname(__DIR__, 2) . '/app/UsageReport.php';

/**
 * «ریز مصرف» (app/UsageReport.php): one Jalali month of the ledger per service, the kept archive of
 * closed months and the month's money movements. Everything happens in Bahman / Esfand 1379.
 */
final class UsageReportTest extends IntegrationTestCase
{
    private int $userId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->userId = $this->makeUser();
        wallet_ensure_account(db(), $this->userId);
    }

    private static function utc(string $local): string
    {
        return (new DateTimeImmutable($local, new DateTimeZone('Asia/Tehran')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function tx(string $type, int $amount, int $after, string $at, string $refType = '', string $refId = '', ?array $meta = null, ?string $key = null): void
    {
        db()->prepare('INSERT INTO ellsms_wallet_transactions (user_id, type, amount, balance_before, balance_after, reference_type, reference_id, idempotency_key, metadata, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$this->userId, $type, $amount, $after, $after, $refType, $refId, $key ?? 'us:' . bin2hex(random_bytes(8)), $meta === null ? null : json_encode($meta), self::utc($at)]);
    }

    private function seedMonth(): void
    {
        $this->tx('purchase', 1000000, 1000000, '2001-02-18 23:59:00');                                     // Bahman's last minute
        $this->tx('purchase', 500000, 1500000, '2001-02-19 00:01:00', 'payment', '1');                      // ۱ اسفند
        foreach ([1, 2, 3] as $i) $this->tx('sms_debit', -1000, 1490000, '2001-02-20 10:00:00', 'bulk_job', '77001', []);
        $this->tx('sms_debit', -5000, 1480000, '2001-02-20 11:00:00', 'direct_send', 'd1', ['sent' => 4]);
        $this->tx('reservation_release', 2000, 1482000, '2001-02-20 11:00:01', 'direct_send', 'd1', null, 'release:direct_send:d1');
        $this->tx('delivery_refund', 1000, 1483000, '2001-02-21 10:00:00', 'bulk_item', '5', ['charged' => 1000]);
        $this->tx('refund', 700, 1483700, '2001-02-21 11:00:00', 'api_dispatch', 'p', ['attempt_id' => 1]);
        $this->tx('sms_debit', -800, 1482900, '2001-02-22 10:00:00', 'telegram_campaign', '9', []);
        $this->tx('sms_debit', -800, 1482900, '2001-02-22 10:00:00', 'telegram_campaign', '9', []);
        $this->tx('sms_debit', -100, 1482900, '2001-02-22 10:05:00', 'telegram_lookup', '3', []);
        $this->tx('sms_debit', -600, 1482300, '2001-02-23 10:00:00', 'bale_send', 'b1', ['messages' => 2, 'channel' => 'bale']);
        $this->tx('sms_debit', -9000, 1473300, '2001-02-24 10:00:00', 'voice_message', '4', ['answered' => 3]);
        $this->tx('ai_debit', -400, 1472900, '2001-02-24 11:00:00', 'ai_usage', 'job:1', ['tokens' => 10]);
        $this->tx('number_purchase', -200000, 1272900, '2001-03-20 23:59:00', 'number_order', '8');         // the last day
        $this->tx('manual_debit', -900, 1272000, '2001-03-20 23:59:30', 'admin_adjustment', '1');           // not usage
        $this->tx('sms_debit', -77, 1271900, '2001-03-21 00:00:01', 'direct_send', 'd2', ['sent' => 1]);    // ۱ فروردین
    }

    public function testAMonthPerServiceStartsFromZeroAndEndsWithIt(): void
    {
        $this->seedMonth();
        $m = usage_month($this->userId, 1379, 12);
        $s = $m['services'];
        $this->assertSame(['sms', 'telegram', 'number', 'voice', 'ai', 'bale'], array_keys($s), 'display order; nothing for unused services');
        $this->assertSame([7, 8000, 1700, 6300], [$s['sms']['count'], $s['sms']['charged'], $s['sms']['refunded'], $s['sms']['net']]);
        $this->assertSame(['count' => 3, 'charged' => 3000, 'refunded' => 1000], $s['sms']['sources']['bulk_job'], 'a bulk refund belongs to bulk sends');
        $this->assertSame([2, 1700], [$s['telegram']['count'], $s['telegram']['net']], 'a checked number is paid for but is not a message');
        $this->assertSame([1, 200000], [$s['number']['count'], $s['number']['net']]);
        $this->assertSame([3, 9000], [$s['voice']['count'], $s['voice']['net']]);
        $this->assertSame([2, 600], [$s['bale']['count'], $s['bale']['net']]);
        $this->assertSame($m['charged'] - $m['refunded'], $m['net']);
        $this->assertSame(array_sum(array_column($s, 'net')), $m['net']);

        $this->assertSame([2, 4, 5, 6, 30], array_keys($m['days']), 'the last minute of the month is its 30th day');
        $this->assertSame($m['charged'], array_sum(array_map('array_sum', $m['days'])));
        $this->assertSame(501700, $m['in'], 'returned reservations are not money in');
        $this->assertSame($m['charged'] + 900, $m['out']);

        $this->assertSame(77, usage_month($this->userId, 1380, 1)['net'], 'the next month starts from zero');
        $this->assertSame(0, usage_month($this->userId, 1379, 11)['net']);
    }

    public function testSourcesThatAreNotUsageAndUnknownSends(): void
    {
        foreach (['purchase', 'manual_debit', 'transfer_out', 'transfer_in', 'reseller_profit', 'reservation_release', 'currency_conversion'] as $type) {
            $this->assertNull(usage_source($type, 'bulk_job'), $type);
        }
        $this->assertNull(usage_source('refund', 'invoice'));
        $this->assertSame('sms_other', usage_source('sms_debit', 'something_new'));
        $this->assertSame('whatsapp', usage_source('sms_debit', 'whatsapp_campaign'));
        $this->assertSame('bale', usage_source('sms_debit', 'bale_send'));
        $this->assertSame('bale', usage_source('refund', 'bale_send'));
        foreach (usage_sources() as $key => [$service]) $this->assertArrayHasKey($service, usage_services(), $key);
    }

    public function testTheArchiveKeepsClosedMonthsOnly(): void
    {
        $this->seedMonth();
        $now = new DateTimeImmutable('2001-03-25 09:00:00', new DateTimeZone('UTC')); // ۵ فروردین ۱۳۸۰
        $history = usage_history($this->userId, $now);
        $this->assertSame([[1380, 1], [1379, 12], [1379, 11]], array_map(static fn(array $h): array => [$h['jy'], $h['jm']], $history), 'back to the first ledger entry');
        $this->assertSame([77, 6300], [$history[0]['net'], $history[1]['services']['sms']['net']]);
        $kept = db()->prepare('SELECT CONCAT(jyear, "-", jmonth) FROM ellsms_usage_months WHERE user_id = ? ORDER BY 1');
        $kept->execute([$this->userId]);
        $this->assertSame(['1379-11', '1379-12'], $kept->fetchAll(\PDO::FETCH_COLUMN), 'never the month in progress');
        $this->assertSame($history, usage_history($this->userId, $now), 'the kept months read the same');

        // Within a day of the month's end it is still computed live.
        db()->prepare('DELETE FROM ellsms_usage_months WHERE user_id = ?')->execute([$this->userId]);
        usage_history($this->userId, new DateTimeImmutable('2001-03-21 05:00:00', new DateTimeZone('UTC')));
        $kept->execute([$this->userId]);
        $this->assertSame(['1379-11'], $kept->fetchAll(\PDO::FETCH_COLUMN));
        $this->assertSame([], usage_history($this->makeUser(), $now));
    }

    public function testRequestedMonthIsTheCurrentOneByDefault(): void
    {
        $now = new DateTimeImmutable('2026-11-16 09:00:00', new DateTimeZone('UTC')); // ۲۵ آبان ۱۴۰۵
        $this->assertSame([1405, 8], usage_requested_month([], $now));
        $this->assertSame([1404, 12], usage_requested_month(['y' => '۱۴۰۴', 'm' => '۱۲'], $now));
        $this->assertSame([1405, 8], usage_requested_month(['y' => '1405', 'm' => '9'], $now));
    }

    public function testMovementsAddUpAndABulkSendAcrossMonthsIsClipped(): void
    {
        $this->seedMonth();
        $this->tx('sms_debit', -2000, 1271900, '2001-03-21 00:30:00', 'bulk_job', '77001', []);

        $range = statement_month_range(1379, 12);
        [$where, $params] = usage_movements_where($this->userId, $range, '');
        $index = usage_movements_index($where, $params);
        $rows = usage_movements($where, $params, $index, 50, 0);
        $this->assertCount($index['count'], $rows);
        $this->assertSame(array_slice($rows, 4, 3), usage_movements($where, $params, $index, 3, 4), 'pages are slices of the same list');
        $m = usage_month($this->userId, 1379, 12);
        $this->assertSame($m['in'] - $m['out'], array_sum(array_map(static fn(array $r): int => (int)$r['amount'], $rows)), 'the rows are the month');
        $this->assertNotContains('reservation_release', array_column($rows, 'type'));
        $byRef = array_column($rows, null, 'reference_id');
        $this->assertSame(-3000, (int)$byRef['77001']['amount'], 'only this month\'s part of the send');
        $this->assertSame(3, $byRef['77001']['messages']);
        $this->assertSame([-1600, 2], [(int)$byRef['9']['amount'], $byRef['9']['messages']], 'a Telegram campaign is one row too');
        $this->assertSame(1482000, (int)$byRef['d1']['balance_after'], 'the balance once the unspent part came back');

        [$where, $params] = usage_movements_where($this->userId, $range, 'in');
        $this->assertSame(3, usage_movements_index($where, $params)['count']);
    }
}
