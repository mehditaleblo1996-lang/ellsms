<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/app/Reports/SenderReport.php';

/**
 * «گزارش شماره‌های فرستنده» (public/sender-report.php, app/Reports/SenderReport.php) over REAL HTTP: a row
 * per line and per customer, operators, gateways and statuses, what a customer may see — and that a
 * cached page runs no count until a day of its range is rebuilt.
 */
final class SenderReportHttpTest extends TestCase
{
    private const DAY_UTC = '2020-04-07';
    /** No such gateway row is needed: the report reads gateway_id off the messages. */
    private const GATEWAY_ID = 987001;

    private $serverProc = null;
    private int $port;
    private string $sessionDir;
    private int $adminId = 0;
    private int $customerId = 0;
    private int $orgId = 0;
    private int $otherOrgId = 0;
    private int $jobId = 0;
    private array $attemptIds = [];
    private int $outboundId = 0;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();

        $db = db();
        foreach (['admin' => 1, 'customer' => 0] as $who => $isAdmin) {
            $db->prepare('INSERT INTO user_ (username, active, deleted) VALUES (?,1,0)')->execute(['sndreport' . $who . '_' . bin2hex(random_bytes(5))]);
            $id = (int)$db->lastInsertId();
            $db->prepare('DELETE FROM ellsms_meta WHERE user_id = ?')->execute([$id]);
            $db->prepare('INSERT INTO ellsms_meta (user_id, panel_access, is_admin, originator) VALUES (?,1,?,?)')->execute([$id, $isAdmin, '3000777']);
            $isAdmin ? $this->adminId = $id : $this->customerId = $id;
        }
        $this->orgId = (int)create_organization($this->customerId, 'Operator Report Org ' . bin2hex(random_bytes(3)))['organization_id'];
        $this->seedSends();

        $this->sessionDir = sys_get_temp_dir() . '/ellsms_sndreport_sess_' . bin2hex(random_bytes(6));
        mkdir($this->sessionDir, 0700, true);
        $this->port = 19700 + random_int(0, 90);
        $env = [
            'APP_ENV'         => 'testing',
            'BACKEND_DB_HOST' => (string)getenv('BACKEND_DB_HOST'),
            'BACKEND_DB_PORT' => (string)getenv('BACKEND_DB_PORT'),
            'BACKEND_DB_NAME' => (string)getenv('BACKEND_DB_NAME'),
            'BACKEND_DB_USER' => (string)getenv('BACKEND_DB_USER'),
            'BACKEND_DB_PASS' => (string)getenv('BACKEND_DB_PASS'),
        ];
        $this->serverProc = proc_open(
            [PHP_BINARY, '-d', 'session.save_path=' . $this->sessionDir, '-S', "127.0.0.1:{$this->port}", '-t', dirname(__DIR__, 2) . '/public'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        $this->assertNotFalse($this->serverProc, 'could not start throwaway PHP dev server');
        $booted = false;
        for ($i = 0; $i < 40; $i++) {
            usleep(150000);
            $conn = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if ($conn) { fclose($conn); $booted = true; break; }
        }
        $this->assertTrue($booted, 'throwaway dev server never accepted connections');
    }

    protected function tearDown(): void
    {
        if ($this->serverProc !== null) {
            proc_terminate($this->serverProc);
            proc_close($this->serverProc);
            $this->serverProc = null;
        }
        foreach (glob($this->sessionDir . '/*') ?: [] as $f) { @unlink($f); }
        @rmdir($this->sessionDir);

        $db = db();
        $db->prepare('DELETE FROM ellsms_operator_report_daily WHERE period_date = ?')->execute([self::DAY_UTC]);
        $db->prepare('DELETE FROM ellsms_operator_report_days WHERE period_date = ?')->execute([self::DAY_UTC]);
        $db->prepare('DELETE FROM ellsms_bulk_items WHERE job_id = ?')->execute([$this->jobId]);
        $db->prepare('DELETE FROM ellsms_bulk_jobs WHERE id = ?')->execute([$this->jobId]);
        foreach ($this->attemptIds as $id) {
            $db->prepare('DELETE FROM ellsms_message_attempts WHERE id = ?')->execute([$id]);
        }
        $db->prepare('DELETE FROM outbound_message WHERE id = ?')->execute([$this->outboundId]);
        $db->prepare('DELETE FROM ellsms_wallet_accounts WHERE organization_id IN (?, ?)')->execute([$this->orgId, $this->otherOrgId]);
        $db->prepare('DELETE FROM ellsms_organization_memberships WHERE organization_id IN (?, ?)')->execute([$this->orgId, $this->otherOrgId]);
        $db->prepare('DELETE FROM ellsms_organizations WHERE id IN (?, ?)')->execute([$this->orgId, $this->otherOrgId]);
        foreach ([$this->adminId, $this->customerId] as $id) {
            $db->prepare('DELETE FROM ellsms_audit_log WHERE user_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM ellsms_meta WHERE user_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM user_ WHERE id = ?')->execute([$id]);
        }
    }

    /**
     * MCI (0912…): bulk delivered «سلام», bulk sent «hello…» (161 Latin characters: 2 SMS parts), bulk
     * cancelled, bulk pending, 3 gateway sends delivered «سلام» from line 5000 through gateway GATEWAY_ID,
     * 1 legacy sent «x» (0919…).
     * MTN (0935…): bulk rejected at submission «hi», bulk undelivered «x».
     * => MCI total 6 / received 6 (parts 7 / 7), MTN total 2 / received 0 (parts 2 / 0);
     *    Persian 4 (parts 4), English 4 (parts 5). Every other text is 1 part.
     */
    private function seedSends(): void
    {
        $db = db();
        $at = self::DAY_UTC . ' 08:00:00';
        $db->prepare("INSERT INTO ellsms_bulk_jobs (user_id, organization_id, type, title, originator, status, total_rows, sent_rows, failed_rows, created_at)
                      VALUES (?, ?, 'smart', 'operator report', '3000777', 'processing', 6, 3, 1, ?)")
           ->execute([$this->customerId, $this->orgId, $at]);
        $this->jobId = (int)$db->lastInsertId();
        $items = [
            ['989121111111', 'سلام', 'sent', 'delivered'],
            ['989121111114', 'hello' . str_repeat('o', 156), 'sent', null],
            ['989121111112', 'cancelled', 'cancelled', null],
            ['989121111115', 'later', 'pending', null],
            ['989351111111', 'hi', 'failed', null],
            ['989351111112', 'x', 'sent', 'failed'],
        ];
        $st = $db->prepare('INSERT INTO ellsms_bulk_items (job_id, mobile, content, status, delivery_status, created_at) VALUES (?,?,?,?,?,?)');
        foreach ($items as [$mobile, $content, $status, $delivery]) {
            $st->execute([$this->jobId, $mobile, $content, $status, $delivery, $at]);
        }
        $st = $db->prepare("INSERT INTO ellsms_message_attempts (user_id, reference_type, reference_id, status, destination, delivery_status, attempted_at, originator, content, gateway_id)
                            VALUES (?, 'direct_send', ?, 'accepted', '989122222222', 'delivered', ?, '5000', 'سلام', ?)");
        for ($i = 0; $i < 3; $i++) {
            $st->execute([$this->customerId, 'opr-' . bin2hex(random_bytes(6)), $at, self::GATEWAY_ID]);
            $this->attemptIds[] = (int)$db->lastInsertId();
        }
        $db->prepare("INSERT INTO outbound_message (sender_user_id, originator, destination, content, status, sent_at) VALUES (?, '1000', '09191111111', 'x', 'sent', ?)")
           ->execute([$this->customerId, $at]);
        $this->outboundId = (int)$db->lastInsertId();
    }

    private function dayQuery(array $extra = []): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', self::DAY_UTC));
        [$jy, $jm, $jd] = gregorian_to_jalali($y, $m, $d);
        return http_build_query(['from_y' => $jy, 'from_m' => $jm, 'from_d' => $jd, 'to_y' => $jy, 'to_m' => $jm, 'to_d' => $jd] + $extra);
    }

    private static function n(int $n): string
    {
        return to_persian_digits(number_format($n));
    }

    /** The part's visible text, tags dropped and spaces folded. */
    private static function text(string $html): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $html))));
    }

    private function part(string $part, int $viewer, array $query = []): string
    {
        $r = $this->request('/sender-report.php?' . $this->dayQuery($query + ['_part' => $part]), $this->sessionFor($viewer));
        $this->assertSame(200, $r['code'], substr($r['body'], 0, 400));
        $this->assertStringContainsString('X-Lazy-Part: ' . $part, $r['headers'], substr($r['body'], 0, 400));
        return $r['body'];
    }

    private function forgetCache(): void
    {
        foreach (glob(sender_report_cache_dir() . '/*') ?: [] as $f) @unlink($f);
    }

    /** Pretends every cached answer is older than its lifetime, so the built days are looked at again. */
    private function ageCache(): void
    {
        foreach (glob(sender_report_cache_dir() . '/*.json') ?: [] as $f) {
            $c = json_decode((string)file_get_contents($f), true);
            $c['checked_at'] = 0;
            file_put_contents($f, json_encode($c, JSON_UNESCAPED_UNICODE));
        }
    }

    public function testADayNotBuiltYetIsReportedNotCountedLive(): void
    {
        $this->forgetCache();
        $body = $this->part('report', $this->adminId, ['user_id' => $this->customerId]);
        $this->assertStringContainsString('snd-pending', $body);
        $this->assertStringContainsString('ارسالی پیدا نشد', $body);
    }

    public function testLinesCustomersOperatorsAndGateways(): void
    {
        operator_report_rebuild_day(self::DAY_UTC);
        $this->forgetCache();
        $shell = $this->request('/sender-report.php?' . $this->dayQuery(), $this->sessionFor($this->adminId));
        $this->assertSame(200, $shell['code']);
        $this->assertStringContainsString('href="/sender-report.php"', $shell['body'], 'sidebar entry');
        $this->assertStringContainsString('بر اساس کاربر', $shell['body']);

        // The customer's three lines: 3000777 (4 sent, 5 parts), 5000 (3), 1000 (1).
        $lines = $this->part('report', $this->adminId, ['view' => 'users', 'user_id' => $this->customerId]);
        $this->assertStringNotContainsString('snd-pending', $lines);
        foreach (['3000777' => 4, '5000' => 3, '1000' => 1] as $line => $n) {
            $this->assertMatchesRegularExpression('~<bdi>' . $line . '</bdi></a></td><td class="num snd-num snd-total" data-v="' . $n . '">~s', $lines);
        }
        $this->assertStringContainsString('<b class="snd-share">۷۵٪</b>', $lines, 'MCI got 6 of 8');
        $this->assertStringContainsString('#' . self::GATEWAY_ID, $lines, 'the gateway card');
        $this->assertStringContainsString('gateway_id=' . self::GATEWAY_ID, $lines);
        $this->assertStringContainsString(self::n(9) . ' پارت', self::text($lines));

        // Customers: one row, three lines, 8 messages.
        $users = $this->part('report', $this->adminId, ['view' => 'users', 'gateway_id' => '']);
        $this->assertMatchesRegularExpression('~user_id=' . $this->customerId . '[^>]*>[^<]*</a>(?:<small[^>]*>[^<]*</small>)?</td><td class="num" data-v="3">[^<]*</td><td class="num snd-num snd-total" data-v="8">~u', $users);

        // One line opened, typed with Persian digits; and its days.
        $line = $this->part('report', $this->adminId, ['sender' => '۵۰۰۰', 'user_id' => $this->customerId]);
        $this->assertStringContainsString('data-v="3"', $line);
        $this->assertStringNotContainsString('<bdi>3000777</bdi>', $line);
        $daily = $this->part('daily', $this->adminId, ['sender' => '5000', 'user_id' => $this->customerId]);
        $this->assertStringContainsString('<td class="num snd-num snd-total" data-v="3">', $daily);

        // The gateway filter: only the 3 messages that left through it.
        $gw = $this->part('report', $this->adminId, ['gateway_id' => self::GATEWAY_ID]);
        $this->assertStringContainsString('<bdi>5000</bdi>', $gw);
        $this->assertStringNotContainsString('<bdi>3000777</bdi>', $gw);

        $csv = $this->request('/sender-report.php?' . $this->dayQuery(['export' => 1, 'user_id' => $this->customerId]), $this->sessionFor($this->adminId));
        $this->assertStringContainsString("\n3000777,4,5,", $csv['body']);
        $this->assertStringContainsString('"جمع کل",8,9,', $csv['body']);
    }

    public function testCustomerSeesOnlyItsOwnLinesWithoutGatewaysStatusesOrOtherCustomers(): void
    {
        operator_report_rebuild_day(self::DAY_UTC);
        $this->forgetCache();
        $body = $this->part('report', $this->customerId, ['view' => 'users', 'user_id' => $this->adminId, 'gateway_id' => self::GATEWAY_ID]);
        $this->assertStringContainsString('<bdi>3000777</bdi>', $body);
        $this->assertStringContainsString('data-v="8"', $body);
        foreach (['درگاه', 'ناموفق', 'رد شده', 'نرخ تحویل', (string)self::GATEWAY_ID, 'user_id='] as $hidden) {
            $this->assertStringNotContainsString($hidden, $body);
        }
        // Another customer (here: the admin's account made a plain one) sees none of it.
        db()->prepare('UPDATE ellsms_meta SET is_admin = 0 WHERE user_id = ?')->execute([$this->adminId]);
        $this->otherOrgId = (int)create_organization($this->adminId, 'Sender Report Other ' . bin2hex(random_bytes(3)))['organization_id'];
        $this->assertStringNotContainsString('3000777', $this->part('report', $this->adminId, ['user_id' => $this->customerId]));
        $csv = $this->request('/sender-report.php?' . $this->dayQuery(['export' => 1]), $this->sessionFor($this->customerId))['body'];
        $this->assertStringContainsString("\n3000777,4,5,", $csv);
        $this->assertStringNotContainsString('رد شده', $csv);
    }

    public function testACachedPageIsServedUntilADayIsRebuilt(): void
    {
        operator_report_rebuild_day(self::DAY_UTC);
        $this->forgetCache();
        $query = ['user_id' => $this->customerId];
        $first = $this->part('report', $this->adminId, $query);

        // Rows changed behind the cache's back, with no rebuild: neither a fresh nor an expired entry recounts.
        db()->prepare('UPDATE ellsms_operator_report_daily SET message_count = message_count * 10 WHERE period_date = ?')->execute([self::DAY_UTC]);
        $this->assertSame($first, $this->part('report', $this->adminId, $query), 'served from the cache');
        $this->ageCache();
        $this->assertSame($first, $this->part('report', $this->adminId, $query), 'no day was rebuilt: the same answer is good again');

        // A rebuilt day (its built_at moves) is picked up once the entry expires.
        db()->prepare('UPDATE ellsms_operator_report_days SET built_at = built_at + INTERVAL 1 MINUTE WHERE period_date = ?')->execute([self::DAY_UTC]);
        $this->assertSame($first, $this->part('report', $this->adminId, $query));
        $this->ageCache();
        $this->assertStringContainsString('data-v="80"', $this->part('report', $this->adminId, $query));
    }

    private function sessionFor(int $userId): string
    {
        $now = time();
        $data = ['uid' => $userId, '_created_at' => $now, '_last_activity' => $now];
        $sid = bin2hex(random_bytes(16));
        $encoded = '';
        foreach ($data as $key => $value) { $encoded .= $key . '|' . serialize($value); }
        file_put_contents($this->sessionDir . '/sess_' . $sid, $encoded);
        return $sid;
    }

    /** @return array{code:int, body:string, headers:string} */
    private function request(string $path, ?string $sessionId): array
    {
        $ch = curl_init("http://127.0.0.1:{$this->port}{$path}");
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true];
        if ($sessionId !== null) {
            $opts[CURLOPT_COOKIE] = 'ELLSMS_SESSION=' . $sessionId;
        }
        curl_setopt_array($ch, $opts);
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        return ['code' => $code, 'body' => substr($raw, $headerSize), 'headers' => substr($raw, 0, $headerSize)];
    }
}
