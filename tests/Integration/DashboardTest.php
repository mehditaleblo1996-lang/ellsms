<?php

declare(strict_types=1);

namespace Tests\Integration;

require_once dirname(__DIR__, 2) . '/app/Dashboard.php';

/**
 * The dashboard reads ELLSMS's own send records (bulk items by claimed_at, gateway send attempts),
 * never the legacy outbound_message table, and a customer only sees their own sends.
 */
final class DashboardTest extends IntegrationTestCase
{
    public function testTodayCountsCombineBulkItemsAndGatewaySendsAndRespectTheScope(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $now = gmdate('Y-m-d H:i:s');
        $old = gmdate('Y-m-d H:i:s', time() - 3 * 86400);

        $job = $this->makeJob($owner, 'processing', 6);
        $this->item($job, 'sent', 'delivered', $now);
        $this->item($job, 'sent', 'sent', $now);
        $this->item($job, 'sent', 'expired', $now);
        $this->item($job, 'failed', null, $now);
        $this->item($job, 'sent', 'delivered', $old);   // not today
        $this->item($job, 'pending', null, null);       // not sent yet

        $otherJob = $this->makeJob($other, 'done', 1);
        $this->item($otherJob, 'sent', 'delivered', $now);

        db()->prepare(
            "INSERT INTO ellsms_message_attempts (user_id, reference_type, reference_id, status, error_code, destination, delivery_status, attempted_at)
             VALUES (?, 'direct_send', 'd1', 'accepted', '', '989121234567', 'delivered', UTC_TIMESTAMP())"
        )->execute([$owner]);

        $mine = dashboard_today_counts([$owner]);
        // Today's counts also carry their SMS parts: the bulk rows' one-part texts; the direct send has no text.
        // total = 4 accepted + 1 refused; not_delivered = 4 − 2 delivered: the one still "sent" and the expired one.
        self::assertSame(['sent' => 4, 'delivered' => 2, 'failed' => 2, 'send_failed' => 1,
                          'sent_parts' => 3, 'delivered_parts' => 1, 'failed_parts' => 2, 'send_failed_parts' => 1,
                          'total' => 5, 'not_delivered' => 2, 'total_parts' => 4, 'not_delivered_parts' => 2], $mine);
        self::assertSame($mine['total'], $mine['not_delivered'] + $mine['delivered'] + $mine['send_failed'], 'the dashboard cards add up');

        $all = dashboard_today_counts(null);
        self::assertGreaterThanOrEqual(5, $all['sent'], 'an admin also sees the other account');

        self::assertSame(0, array_sum(array_map(static fn(array $r): int => $r['user_id'] === $other ? 1 : 0, dashboard_recent_messages([$owner]))));
        $recent = dashboard_recent_messages([$owner], 10);
        self::assertCount(6, $recent, 'five settled bulk rows (four today, one older) plus the direct send');
        self::assertSame('delivered', $recent[array_key_last($recent)]['status']['status']);

        $days = dashboard_daily_sent([$owner], 7);
        self::assertCount(7, $days);
        self::assertSame(4, end($days), 'today: three accepted bulk rows plus the direct send');
        self::assertSame(5, array_sum($days));

        self::assertSame(1, dashboard_queued_count([$owner]), 'six rows, four settled, one pending counted by the job counters');

        $breakdown = dashboard_daily_breakdown([$owner], 7);
        self::assertSame(
            ['sent' => 4, 'delivered' => 2, 'failed' => 2, 'pending' => 1, 'send_failed' => 1],
            end($breakdown),
            'today: expired + failed at send are failures, the one still "sent" waits for its report'
        );
        // The mobile app's chart asks for SMS parts too: the bulk rows' one-part texts; the direct send has no text.
        $withParts = dashboard_daily_breakdown([$owner], 7, true);
        self::assertSame(
            ['sent' => 4, 'delivered' => 2, 'failed' => 2, 'pending' => 1, 'send_failed' => 1,
             'sent_parts' => 3, 'delivered_parts' => 1, 'failed_parts' => 2, 'pending_parts' => 1, 'send_failed_parts' => 1],
            end($withParts)
        );
    }

    public function testHourlyCountsSplitTodayAndYesterdayAndAddUpToTodaysTotal(): void
    {
        $owner = $this->makeUser();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $tehran = $now->setTimezone(new \DateTimeZone('Asia/Tehran'));
        $hour = (int)$tehran->format('G');
        $job = $this->makeJob($owner, 'done', 4);
        $at = $now->format('Y-m-d H:i:s');
        $this->item($job, 'sent', 'delivered', $at);
        $this->item($job, 'failed', null, $at);
        $this->item($job, 'sent', null, $now->modify('-1 day')->format('Y-m-d H:i:s'));
        $this->item($job, 'sent', null, $now->modify('-2 day')->format('Y-m-d H:i:s')); // neither day
        db()->prepare(
            "INSERT INTO ellsms_message_attempts (user_id, reference_type, reference_id, status, error_code, destination, attempted_at)
             VALUES (?, 'direct_send', 'h1', 'accepted', '', '989121234567', ?)"
        )->execute([$owner, $at]);

        $hours = dashboard_hourly_counts([$owner]);
        self::assertCount($hour + 1, $hours['today'], 'hours still to come are not drawn');
        self::assertCount(24, $hours['yesterday']);
        self::assertSame(3, $hours['today'][$hour]);
        self::assertSame(1, $hours['yesterday'][$hour]);
        self::assertSame(dashboard_today_counts([$owner])['total'], array_sum($hours['today']));
        self::assertSame(1, array_sum($hours['yesterday']));
    }

    public function testDailyBreakdownCountsEveryPartOfALongMessage(): void
    {
        $owner = $this->makeUser();
        $job = $this->makeJob($owner, 'done', 2);
        $now = gmdate('Y-m-d H:i:s');
        // 71 Persian letters: past one Unicode part (70), so two parts of 67.
        $this->item($job, 'sent', 'delivered', $now, str_repeat('س', 71));
        $this->item($job, 'failed', null, $now, str_repeat('س', 71));

        $days = dashboard_daily_breakdown([$owner], 30, true);
        self::assertCount(30, $days);
        $today = end($days);
        self::assertSame([2, 1, 1], [$today['sent'] + $today['send_failed'], $today['delivered'], $today['send_failed']], 'two messages');
        self::assertSame([4, 2, 2], [$today['sent_parts'] + $today['send_failed_parts'], $today['delivered_parts'], $today['send_failed_parts']], 'four parts');
        $web = dashboard_daily_breakdown([$owner], 7);
        self::assertArrayNotHasKey('sent_parts', end($web), 'the web dashboard asks for counts only');
    }

    public function testYesterdayIsCountedOnlyUpToThisTimeOfDay(): void
    {
        $owner = $this->makeUser();
        $job = $this->makeJob($owner, 'done', 2);
        $this->item($job, 'sent', 'delivered', gmdate('Y-m-d H:i:s', time() - 86400 - 1)); // yesterday, before now
        $this->item($job, 'sent', 'delivered', gmdate('Y-m-d H:i:s', time() - 86400 + 600)); // yesterday, after now

        self::assertSame(['sent' => 1, 'delivered' => 1, 'failed' => 0, 'send_failed' => 0, 'total' => 1, 'not_delivered' => 0], dashboard_yesterday_counts_so_far([$owner]));
    }

    private function makeJob(int $userId, string $status, int $total): int
    {
        db()->prepare(
            "INSERT INTO ellsms_bulk_jobs (user_id, title, originator, total_rows, sent_rows, failed_rows, status)
             VALUES (?, 'dash', '5000', ?, 4, 1, ?)"
        )->execute([$userId, $total, $status]);
        return (int)db()->lastInsertId();
    }

    private function item(int $jobId, string $status, ?string $delivery, ?string $claimedAt, string $content = 'x'): void
    {
        db()->prepare(
            "INSERT INTO ellsms_bulk_items (job_id, mobile, content, status, delivery_status, claimed_at) VALUES (?, ?, ?, ?, ?, ?)"
        )->execute([$jobId, '98912' . random_int(1000000, 9999999), $content, $status, $delivery, $claimedAt]);
    }
}
