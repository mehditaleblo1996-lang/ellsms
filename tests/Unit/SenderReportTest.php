<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/Reports/SenderReport.php';

/** The pure parts of app/Reports/SenderReport.php. */
final class SenderReportTest extends TestCase
{
    public function testRangeIsOrderedCappedAndNeverPastToday(): void
    {
        self::assertSame(['2026-01-01', '2026-01-05'], sender_report_range('2026-01-05', '2026-01-01', '2026-02-01'));
        self::assertSame(['2026-01-10', '2026-02-01'], sender_report_range('2026-01-10', '2026-05-01', '2026-02-01'));
        self::assertSame(['2026-02-01', '2026-02-01'], sender_report_range('2026-03-01', '2026-05-01', '2026-02-01'));
        [$from, $to] = sender_report_range('2020-01-01', '2026-02-01', '2026-02-01');
        self::assertSame(SENDER_REPORT_MAX_DAYS, sender_report_days($from, $to));
    }

    public function testTypedLineMatchesExactlyThenByPart(): void
    {
        self::assertSame('985000', sender_report_sender_input(' +98 ۵۰۰۰ '));
        self::assertSame('خط اشتراکی', sender_report_sender_input('خط اشتراکی'));
        $lines = ['5000', '50004', '985000123', '3000'];
        self::assertSame(['5000'], sender_report_match($lines, '5000'));
        self::assertSame(['985000123'], sender_report_match($lines, '5000123'));
        self::assertSame(['5000'], sender_report_match($lines, '985000'));
        self::assertSame(['5000', '50004', '985000123'], sender_report_match($lines, '500'));
        self::assertSame([], sender_report_match($lines, '777'));
    }

    public function testBucketsAddUpAndLeaveOutQueuedAndCancelled(): void
    {
        $rows = [
            [7, '5000', 'mci', 'همراه اول', 1, 'delivered', 10, 20],
            [7, '5000', 'mtn', 'ایرانسل', 1, 'expired', 2, 2],
            [8, '5000', 'mtn', 'ایرانسل', 2, 'unknown', 3, 3],
            [8, '3000', 'mci', 'همراه اول', 0, 'queued', 100, 100],
            [8, '3000', 'mci', 'همراه اول', 0, 'cancelled', 50, 50],
        ];
        $t = sender_report_total($rows);
        self::assertSame([15, 25], [$t['n'], $t['p']]);
        self::assertSame([10, 3, 2, 100, 50], array_column($t['groups'], 0));
        self::assertSame($t['n'], array_sum(array_column($t['ops'], 0)));
        $lines = sender_report_fold($rows, 1);
        self::assertSame([5000, 3000], array_keys($lines));
        self::assertCount(2, $lines[5000]['users']);
        self::assertSame(0, $lines[3000]['n']);
    }

    public function testEveryReportStatusBelongsToOneGroup(): void
    {
        $grouped = array_merge(...array_column(SENDER_REPORT_GROUPS, 1));
        self::assertEqualsCanonicalizing(array_keys(OPERATOR_REPORT_STATUSES), $grouped);
    }

    public function testCacheRecomputesOnlyWhenItsDaysChange(): void
    {
        self::assertSame(sender_report_fingerprint(['2026-01-01' => 'a']), sender_report_fingerprint(['2026-01-01' => 'a']));
        self::assertNotSame(sender_report_fingerprint(['2026-01-01' => 'a']), sender_report_fingerprint(['2026-01-01' => 'b']));
    }
}
