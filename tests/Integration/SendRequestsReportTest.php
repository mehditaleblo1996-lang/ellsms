<?php

declare(strict_types=1);

namespace Tests\Integration;

require_once dirname(__DIR__, 2) . '/app/Reports/SendRequests.php';
require_once dirname(__DIR__, 2) . '/app/import.php';

/**
 * «ارسال‌های پیامک انبوه» (app/Reports/SendRequests.php): one row per send — a direct send's recipients
 * grouped by their reference id, a one-to-many or gradual bulk job as itself — while P2P and smart
 * jobs stay out; a request opens its own recipients through the per-recipient list's 'group' filter.
 */
final class SendRequestsReportTest extends IntegrationTestCase
{
    private int $owner;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->makeUser();
        $this->other = $this->makeUser();
    }

    public function testOneRowPerSendWithItsCountsAndP2pLeftOut(): void
    {
        // A direct send to three numbers (one failed), another one to a single number.
        $this->attempt($this->owner, 'refA', '989121000001', 'accepted', 'delivered', '2026-10-20 08:00:00');
        $this->attempt($this->owner, 'refA', '989121000002', 'accepted', null, '2026-10-20 08:00:00');
        $this->attempt($this->owner, 'refA', '989121000003', 'failed', null, '2026-10-20 08:00:00');
        $this->attempt($this->owner, 'refB', '989121000004', 'accepted', null, '2026-10-20 09:00:00');
        $this->attempt($this->other, 'refC', '989129999999', 'accepted', null, '2026-10-20 09:30:00');

        // A large «ارسال پیامک» send (one to many) and a P2P file send.
        $oneToMany = $this->makeJob($this->owner, 'onetomany', '2026-10-20 10:00:00');
        $this->bulkItem($oneToMany, '989121000010', 'sent', 'delivered', 'سلام همه');
        $this->bulkItem($oneToMany, '989121000011', 'failed', null, 'سلام همه');
        $this->bulkItem($oneToMany, '989121000012', 'pending', null, 'سلام همه');
        $p2p = $this->makeJob($this->owner, 'p2p', '2026-10-20 10:30:00');
        $this->bulkItem($p2p, '989121000020', 'sent', null, 'per row 1');

        $f = $this->filters([]);
        $rows = send_requests_page($f, [$this->owner], true, 0, 100);
        self::assertSame(['bulk', 'attempt'], array_column($rows, 'source'), 'newest first; the P2P job, the single-number send and the other account are not here');
        self::assertSame(2, send_requests_count($f, [$this->owner], true));

        [$job, $three] = $rows;
        self::assertSame('onetomany', $job['type_key']);
        self::assertSame('سلام همه', $job['content']);
        self::assertSame('فارسی', $job['format_label']);
        self::assertSame([3, 1, 1, 1, 1], [$job['total'], $job['ok_count'], $job['delivered_count'], $job['failed_count'], $job['queued_count']]);
        self::assertSame('B' . $oneToMany, $job['group']);

        self::assertSame([3, 2, 1, 1], [$three['total'], $three['ok_count'], $three['delivered_count'], $three['failed_count']]);
        self::assertSame('direct', $three['type_key']);
        self::assertSame('D:refA', $three['group']);

        // The request's recipients in the per-recipient list.
        $recipients = sent_report_page($this->filters(['group' => 'D:refA', 'per_page' => 25]), [$this->owner], true)['rows'];
        self::assertEqualsCanonicalizing(['989121000001', '989121000002', '989121000003'], array_column($recipients, 'destination'));
        $jobRecipients = sent_report_page($this->filters(['group' => 'B' . $oneToMany, 'per_page' => 25]), [$this->owner], true)['rows'];
        self::assertCount(3, $jobRecipients);
        self::assertSame('onetomany', $jobRecipients[0]['report_type']);
        self::assertSame('پیامک انبوه', $jobRecipients[0]['type_label']);


        // A job that is not the first row of the page (its counts are read by position).
        $older = $this->makeJob($this->owner, 'onetomany', '2026-10-20 07:00:00');
        $this->bulkItem($older, '989121000030', 'sent', null, 'older');
        $page = send_requests_page($f, [$this->owner], true, 0, 100);
        self::assertSame('older', end($page)['content']);

        // Filters: type and text.
        $sum = send_requests_summary($f, [$this->owner], true);
        self::assertSame(3, $sum['requests']);
        self::assertSame(3 + 3 + 3, $sum['total']);
        self::assertCount(2, send_requests_page($this->filters(['type' => 'onetomany']), [$this->owner], true, 0, 100));
        self::assertCount(1, send_requests_page($this->filters(['type' => 'direct']), [$this->owner], true, 0, 100));
        self::assertSame([$oneToMany], array_column(send_requests_page($this->filters(['q' => 'سلام']), [$this->owner], true, 0, 100), 'id'));
    }

    public function testTheImportPipelineKeepsTheOneToManyType(): void
    {
        db()->prepare("INSERT INTO ellsms_import_jobs (user_id, source_type, originator, original_filename, storage_key, status, total_rows, chunk_size)
                       VALUES (?, 'onetomany', '50004000', 'x.csv', 'imports/x.csv', 'uploaded', 1, 1000)")->execute([$this->owner]);
        $importId = (int)db()->lastInsertId();
        $bulkId = import_create_bulk_job(db(), $importId, ['id' => $this->owner], '50004000', 'big send', null, null, 'onetomany');
        $type = db()->query('SELECT type FROM ellsms_bulk_jobs WHERE id = ' . $bulkId)->fetchColumn();
        self::assertSame('onetomany', $type);
    }

    public function testOnlyTheOwnerOrAnAdminCancelsAndOnlyWhileTheJobRuns(): void
    {
        $row = ['source' => 'bulk', 'job_status' => 'processing', 'user_id' => 7];
        self::assertTrue(send_requests_can_cancel($row, 7, false));
        self::assertFalse(send_requests_can_cancel($row, 8, false));
        self::assertTrue(send_requests_can_cancel($row, 8, true));
        self::assertFalse(send_requests_can_cancel(['job_status' => 'done'] + $row, 7, false));
        self::assertFalse(send_requests_can_cancel(['job_status' => 'staged'] + $row, 7, false), 'an unconfirmed job is cancelled where it is confirmed');
        self::assertFalse(send_requests_can_cancel(['source' => 'attempt', 'job_status' => null] + $row, 7, true));
    }

    public function testSharesAddUp(): void
    {
        self::assertSame(['ok' => 50, 'failed' => 25, 'queued' => 25], send_requests_shares(4, 2, 1, 1));
        self::assertSame(['ok' => 0, 'failed' => 0, 'queued' => 0], send_requests_shares(0, 0, 0, 0));
    }

    private function filters(array $query): array
    {
        [$jy, $jm, $jd] = gregorian_to_jalali(2026, 10, 20);
        return sent_report_filters($query + ['from_y' => $jy, 'from_m' => $jm, 'from_d' => $jd, 'to_y' => $jy, 'to_m' => $jm, 'to_d' => $jd], false, '2026-10-20');
    }

    private function makeJob(int $userId, string $type, string $at): int
    {
        db()->prepare("INSERT INTO ellsms_bulk_jobs (user_id, type, title, originator, total_rows, sent_rows, failed_rows, status, created_at)
                       VALUES (?, ?, 'report', '50004000', 3, 1, 1, 'processing', ?)")
            ->execute([$userId, $type, $at]);
        return (int)db()->lastInsertId();
    }

    private function bulkItem(int $job, string $mobile, string $status, ?string $delivery, string $content): void
    {
        $at = (string)db()->query('SELECT created_at FROM ellsms_bulk_jobs WHERE id = ' . $job)->fetchColumn();
        db()->prepare('INSERT INTO ellsms_bulk_items (job_id, mobile, content, status, delivery_status, created_at, claimed_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$job, $mobile, $content, $status, $delivery, $at, $status === 'pending' ? null : $at]);
    }

    private function attempt(int $userId, string $ref, string $destination, string $status, ?string $delivery, string $at): void
    {
        $report = backend_message_attempts_have_report_columns();
        db()->prepare('INSERT INTO ellsms_message_attempts (user_id, reference_type, reference_id, status, error_code, destination, delivery_status, attempted_at'
            . ($report ? ', originator, content' : '') . ') VALUES (?,?,?,?,?,?,?,?' . ($report ? ',?,?' : '') . ')')
            ->execute(array_merge([$userId, 'direct_send', $ref, $status, '', $destination, $delivery, $at], $report ? ['3000', 'hi all'] : []));
    }
}
