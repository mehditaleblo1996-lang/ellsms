<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * Bale gateways (app/BaleGateways.php, docs/bale-gateways.md) against a PishgamRayan-shaped server:
 * request shapes, charging per outcome, prices and gateways per customer, retry, expiry, cancel, refund,
 * and the copies of a send that leaves later (app/ExtraChannels.php).
 */
final class BaleGatewayTest extends IntegrationTestCase
{
    private const LINE = '5000700701';
    private static $server = null;
    private static string $baseUrl;
    private static string $record;
    private int $userId;
    private int $gatewayId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$baseUrl = 'http://' . $address;
        self::$record = sys_get_temp_dir() . '/ellsms_balegw_' . bin2hex(random_bytes(6)) . '.jsonl';
        self::$server = proc_open([PHP_BINARY, '-S', $address, dirname(__DIR__) . '/fixtures/fake_pishgam_bale_server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['ELLSMS_RECORDER_FILE' => self::$record, 'PHP_CLI_SERVER_WORKERS' => '4']);
        for ($i = 0; $i < 100 && !($c = @fsockopen('tcp://' . $address)); $i++) usleep(50000);
        if (!empty($c)) fclose($c);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) { proc_terminate(self::$server); proc_close(self::$server); }
        @unlink(self::$record);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        putenv('SMS_GATEWAY_MASTER_KEY=bale-gateway-master-key-0123456789abcdef');
        unset($GLOBALS['__balegw_ready']);
        file_put_contents(self::$record, '');
        db()->exec('DELETE FROM ellsms_bale_gateways');
        $this->userId = $this->makeUser(['originator' => self::LINE]);
        wallet_credit($this->userId, 100000, 'purchase', 'test', 'seed:' . $this->userId, 'seed:' . $this->userId);
        $r = balegw_save(['name' => 'Bale', 'code' => 'b_' . bin2hex(random_bytes(3)), 'base_url' => self::$baseUrl, 'token' => 'test-bale-token', 'enabled' => '1',
            'sender_otp' => 'pishgamrayan-bale', 'sender_text' => '50003', 'text_file_id' => '22', 'price_otp' => '۵۰۰', 'price_text' => '300', 'tps' => '50'], 1);
        self::assertTrue($r['ok'], $r['error'] ?? '');
        $this->gatewayId = $r['id'];
    }

    protected function tearDown(): void
    {
        putenv('SMS_GATEWAY_MASTER_KEY');
        parent::tearDown();
    }

    private function user(array $over = []): array
    {
        return $over + ['id' => $this->userId, 'role' => 'user', 'organization_id' => null];
    }

    private function sent(string $method): array
    {
        $rows = array_map(static fn(string $l): array => json_decode($l, true), array_filter(explode("\n", (string)file_get_contents(self::$record))));
        return array_values(array_filter($rows, static fn(array $r): bool => $r['path'] === '/SocialMedia/' . $method));
    }

    /** @return array<string,string> destination => status */
    private function statuses(int $sendId): array
    {
        $st = db()->prepare('SELECT destination, status FROM ellsms_bale_messages WHERE send_id = ? ORDER BY id');
        $st->execute([$sendId]);
        return $st->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    public function testTextIsSentPerRecipientAndOnlyWhatMayHaveGoneOutIsCharged(): void
    {
        $r = balegw_send_create($this->user(), ['content' => 'سلام', 'recipients' => ['989121110100', '989121110001', '989121110002', '989121110003', '989121110100']]);
        self::assertTrue($r['ok'], $r['error'] ?? '');
        self::assertSame([4, 1200], [$r['count'], $r['cost']]);
        self::assertSame(['available' => 98800, 'reserved' => 1200, 'total' => 100000], wallet_balance($this->userId));

        self::assertSame(4, balegw_worker_pass());
        self::assertSame(['989121110100' => 'accepted', '989121110001' => 'failed', '989121110002' => 'unknown', '989121110003' => 'failed'], $this->statuses($r['id']));
        self::assertSame(['available' => 99400, 'reserved' => 0, 'total' => 99400], wallet_balance($this->userId), 'accepted + unknown are charged, the rest is released');
        $call = array_values(array_filter($this->sent('SendSocialMedia'), static fn(array $c): bool => $c['body']['recipientNumbers'] === ['989121110100']))[0];
        self::assertSame(['senderNumber' => '50003', 'messageBody' => 'سلام', 'recipientNumbers' => ['989121110100'], 'socialMediaFileId' => 22], $call['body']);
        self::assertSame('test-bale-token', $call['authorization']);
        self::assertSame('completed', balegw_send_find($this->user(), $r['id'])['status']);
        self::assertSame(0, balegw_worker_pass(), 'nothing is sent twice');

        // An admin learns the unknown one was not sent: refunded, once.
        $id = (int)db()->query("SELECT id FROM ellsms_bale_messages WHERE status = 'unknown'")->fetchColumn();
        self::assertTrue(balegw_message_refund($id, 1));
        self::assertFalse(balegw_message_refund($id, 1));
        self::assertSame(99700, wallet_balance($this->userId)['available']);
    }

    public function testAnOtpUsesTheOtpMethodAndItsCodeIsMaskedAfterwards(): void
    {
        self::assertSame('invalid_code', balegw_send_create($this->user(), ['kind' => 'otp', 'content' => '12a4', 'recipients' => ['989121110100']])['code']);
        $r = balegw_send_create($this->user(), ['kind' => 'otp', 'content' => '۱۲۳۴', 'recipients' => ['989121110100']]);
        balegw_worker_pass();
        self::assertSame(['senderNumber' => 'pishgamrayan-bale', 'codes' => ['1234'], 'recipientNumbers' => ['989121110100']], $this->sent('SendBaleOtp')[0]['body']);
        $m = db()->query('SELECT * FROM ellsms_bale_messages WHERE send_id = ' . $r['id'])->fetch();
        self::assertSame(['accepted', '44515346', 500, '••••'], [$m['status'], $m['provider_message_id'], (int)$m['cost_credits'], $m['content']]);

        // A code nobody sent in time is dropped, not delivered late.
        $late = balegw_send_create($this->user(), ['kind' => 'otp', 'content' => '1234', 'recipients' => ['989121110100']]);
        db()->prepare('UPDATE ellsms_bale_messages SET created_at = ? WHERE send_id = ?')->execute([balegw_now(-600), $late['id']]);
        balegw_worker_pass();
        self::assertSame(['989121110100' => 'failed'], $this->statuses($late['id']));
        self::assertCount(1, $this->sent('SendBaleOtp'));
        self::assertSame(['available' => 99500, 'reserved' => 0, 'total' => 99500], wallet_balance($this->userId));
    }

    public function testCustomerPricesGatewayAndAccess(): void
    {
        self::assertSame(300, balegw_offer($this->user())['price']);
        balegw_user_settings_save($this->userId, null, null, 120, 1);
        self::assertSame([120, 500], [balegw_offer($this->user())['price'], balegw_offer($this->user(), 'otp')['price']]);
        self::assertSame(0, balegw_offer($this->user(['role' => 'admin']))['price']);
        $second = balegw_save(['name' => 'دوم', 'code' => 'second_' . bin2hex(random_bytes(3)), 'base_url' => self::$baseUrl, 'token' => 'x', 'enabled' => '1', 'sender_otp' => 's'], 1);
        balegw_user_settings_save($this->userId, $second['id'], null, null, 1);
        self::assertFalse(balegw_offer($this->user())['ok'], 'their own gateway has no text sender');
        self::assertSame('no_price', balegw_offer($this->user(), 'otp')['code']);
        balegw_user_settings_save($this->userId, null, null, null, 1);
        self::assertNull(balegw_user_settings($this->userId));

        db()->prepare('UPDATE ellsms_bale_gateways SET enabled = 0 WHERE id = ?')->execute([$this->gatewayId]);
        self::assertSame('سرویس Bale در حال حاضر فعال نیست.', balegw_offer($this->user())['reason'], 'a customer does not read the platform\'s own problem');
        self::assertStringContainsString('disabled', extra_channels_html($this->user()));
        self::assertNotNull(extra_channels_error($this->user(), 'bale', 1, 'x'));
    }

    public function testCreditIsCheckedAndNothingIsLeftBehind(): void
    {
        balegw_user_settings_save($this->userId, null, null, 60000, 1);
        $r = balegw_send_create($this->user(), ['content' => 'x', 'recipients' => ['989121110100', '989121110101']]);
        self::assertSame('insufficient_credit', $r['code']);
        self::assertSame(0, (int)db()->query('SELECT COUNT(*) FROM ellsms_bale_sends')->fetchColumn());
        self::assertSame(100000, wallet_balance($this->userId)['available']);
    }

    public function testAPassingRefusalIsRetriedThenGivenUp(): void
    {
        $r = balegw_send_create($this->user(), ['content' => 'x', 'recipients' => ['989121110004']]);
        for ($i = 1; $i <= BALEGW_MAX_ATTEMPTS; $i++) {
            self::assertSame(1, balegw_worker_pass(), "attempt {$i}");
            self::assertSame(['989121110004' => $i < BALEGW_MAX_ATTEMPTS ? 'queued' : 'failed'], $this->statuses($r['id']));
            self::assertSame(0, balegw_worker_pass(), 'it waits before the next try');
            db()->exec("UPDATE ellsms_bale_messages SET available_at = '2020-01-01' WHERE status = 'queued'");
        }
        self::assertSame(100000, wallet_balance($this->userId)['available']);
    }

    public function testAMessageADeadWorkerLeftIsUnknownAndCharged(): void
    {
        $r = balegw_send_create($this->user(), ['content' => 'x', 'recipients' => ['989121110100', '989121110101']]);
        balegw_claim($this->gatewayId, ['text'], 1);
        db()->prepare("UPDATE ellsms_bale_messages SET claimed_at = ? WHERE status = 'sending'")->execute([balegw_now(-3600)]);
        balegw_worker_pass();
        self::assertSame(['989121110100' => 'unknown', '989121110101' => 'accepted'], $this->statuses($r['id']));
        self::assertCount(1, $this->sent('SendSocialMedia'), 'it is never sent again');
        self::assertSame(['available' => 99400, 'reserved' => 0, 'total' => 99400], wallet_balance($this->userId));
    }

    public function testCancelReleasesTheRestAndOnlyTheOwnerMayCancel(): void
    {
        $r = balegw_send_create($this->user(), ['content' => 'x', 'recipients' => ['989121110100', '989121110101', '989121110102'], 'throttle' => [2, 5]]);
        self::assertSame(2, balegw_worker_pass(), 'the third is due in five minutes');
        self::assertFalse(balegw_send_cancel($this->user(['id' => $this->makeUser()]), $r['id']));
        self::assertTrue(balegw_send_cancel($this->user(), $r['id']));
        self::assertFalse(balegw_send_cancel($this->user(), $r['id']));
        self::assertSame(['available' => 99400, 'reserved' => 0, 'total' => 99400], wallet_balance($this->userId));
    }

    public function testArchivingAGatewayFailsItsQueue(): void
    {
        $r = balegw_send_create($this->user(), ['content' => 'x', 'recipients' => ['989121110100']]);
        db()->prepare('UPDATE ellsms_bale_gateways SET enabled = 0 WHERE id = ?')->execute([$this->gatewayId]);
        self::assertSame(0, balegw_worker_pass(), 'a gateway switched off keeps its queue');
        balegw_set_archived($this->gatewayId, true, 1);
        balegw_worker_pass();
        self::assertSame(['989121110100' => 'failed'], $this->statuses($r['id']));
        self::assertSame(100000, wallet_balance($this->userId)['available']);
    }

    public function testABulkJobIsCopiedRowByRowOnce(): void
    {
        db()->prepare("INSERT INTO ellsms_bulk_jobs (user_id, type, title, originator, status, total_rows) VALUES (?, 'p2p', 't', ?, 'pending', 2)")->execute([$this->userId, self::LINE]);
        $jobId = (int)db()->lastInsertId();
        db()->prepare('INSERT INTO ellsms_bulk_items (job_id, mobile, content) VALUES (?,?,?),(?,?,?)')->execute([$jobId, '989121110100', 'یک', $jobId, '989121110101', 'دو']);
        $what = ['bulk_job_id' => $jobId, 'originator' => self::LINE, 'source' => 'bulk', 'ref' => 'bulk:' . $jobId];
        self::assertStringContainsString('۲ پیام در صف ارسال Bale', extra_channels_send($this->user(), 'bale', $what));
        extra_channels_send($this->user(), 'bale', $what);
        self::assertSame(1, (int)db()->query('SELECT COUNT(*) FROM ellsms_bale_sends')->fetchColumn(), 'the same send is never copied twice');
        self::assertSame(2, balegw_worker_pass());
        $texts = array_column(array_column($this->sent('SendSocialMedia'), 'body'), 'messageBody');
        sort($texts);
        self::assertSame(['دو', 'یک'], $texts);
    }

    public function testTheAdminToolsReadTheProvidersAccount(): void
    {
        $g = balegw_get($this->gatewayId);
        $t = balegw_test($g, 1);
        self::assertTrue($t['ok']);
        self::assertStringContainsString('50003', $t['message']);
        self::assertStringNotContainsString('60004', $t['message'], 'a Soroush sender is not a Bale one');
        self::assertSame([22, 23], array_column(balegw_files($g)['files'], 'id'));
        $file = tempnam(sys_get_temp_dir(), 'bale');
        file_put_contents($file, 'x');
        self::assertSame(1234, balegw_file_upload($g, 'لوگو', ['error' => UPLOAD_ERR_OK, 'name' => 'logo.PNG', 'size' => 1, 'tmp_name' => $file])['id']);
        self::assertFalse(balegw_file_upload($g, 'x', ['error' => UPLOAD_ERR_OK, 'name' => 'a.exe', 'size' => 1, 'tmp_name' => $file])['ok']);
        unlink($file);
        balegw_token_put($this->gatewayId, 'wrong');
        self::assertFalse(balegw_test($g, 1)['ok']);
    }

    public function testTelegramOptionIsDisabledWithoutAccess(): void
    {
        $o = extra_channel_options($this->user());
        self::assertNotNull($o['telegram']['reason']);
        self::assertNull($o['bale']['reason']);
        self::assertStringContainsString('ارسال به تلگرام ممکن نیست', (string)extra_channels_error($this->user(), 'telegram', 1, 'x'));
        self::assertSame('bale,telegram_ack', extra_channels_from_post(['also_bale' => '1', 'also_telegram_ack' => '1', 'also_other' => '1']));
    }
}
