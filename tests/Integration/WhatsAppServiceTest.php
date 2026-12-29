<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * WhatsApp service, panel side (app/WhatsApp.php): who may use it, money, the settle pass, webhooks, the
 * WhatsApp copy of an SMS, and linking. The worker's side is simulated by moving rows the way wa-worker does.
 */
final class WhatsAppServiceTest extends IntegrationTestCase
{
    private int $userId;
    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['wa_enabled' => '1', 'wa_price_otp' => '5', 'wa_price_text' => '10', 'wa_price_media' => '20',
                  'wa_default_max_accounts' => '1', 'wa_promo_warn_threshold' => '30'] as $key => $value) {
            set_setting($key, $value);
        }
        $_POST = [];
        $this->userId = $this->makeUser();
        wallet_credit($this->userId, 1000, 'purchase', 'test', 'seed:' . $this->userId, 'seed:wa:' . $this->userId);
        db()->prepare('INSERT INTO ellsms_wa_user_settings (user_id, enabled) VALUES (?, 1)')->execute([$this->userId]);
        db()->prepare("INSERT INTO ellsms_wa_accounts (user_id, phone, status, connected, creds_enc, created_at) VALUES (?, ?, 'active', 1, 'v1:x', ?)")
            ->execute([$this->userId, '989120000' . random_int(100, 999), tg_now()]);
        $this->accountId = (int)db()->lastInsertId();
    }

    protected function tearDown(): void
    {
        $_POST = [];
        set_setting('wa_enabled', '0');
        parent::tearDown();
    }

    private function user(?int $organizationId = null): array
    {
        return ['id' => $this->userId, 'role' => 'user', 'organization_id' => $organizationId];
    }

    private function available(): int
    {
        return wallet_balance($this->userId)['available'];
    }

    private function mark(int $campaignId, string $phone, string $status, string $extra = ''): void
    {
        db()->prepare("UPDATE ellsms_wa_messages SET status = ?, account_id = ?, sent_at = NOW() {$extra} WHERE campaign_id = ? AND phone = ?")
            ->execute([$status, $this->accountId, $campaignId, $phone]);
    }

    private function message(int $campaignId): array
    {
        return db()->query('SELECT * FROM ellsms_wa_messages WHERE campaign_id = ' . $campaignId . ' ORDER BY id LIMIT 1')->fetch();
    }

    public function testOnlyEnabledCustomersMayUseIt(): void
    {
        $this->assertTrue(wa_user_allowed($this->user()));
        $this->assertTrue(wa_copy_offered($this->user()));
        db()->prepare('UPDATE ellsms_wa_user_settings SET enabled = 0 WHERE user_id = ?')->execute([$this->userId]);
        $this->assertFalse(wa_copy_offered($this->user()));
        $this->assertSame('not_enabled', wa_campaign_create($this->user(), ['content' => 'x', 'recipients' => ['989121111111']])['code']);
        set_setting('wa_enabled', '0');
        $this->assertFalse(wa_user_allowed(['id' => $this->userId, 'role' => 'admin']), 'the global switch closes it for everyone');
    }

    public function testReservesWorstCaseChargesWhatWasSentAndReleasesTheRest(): void
    {
        $r = wa_campaign_create($this->user(), ['kind' => 'notify', 'content' => 'سلام', 'recipients' => ['989121111111', '989122222222', '989123333333', '989124444444']]);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertSame(960, $this->available());
        $this->mark($r['id'], '989121111111', 'sent');
        $this->mark($r['id'], '989122222222', 'delivered');
        $this->mark($r['id'], '989123333333', 'read');
        $this->mark($r['id'], '989124444444', 'failed', ", error_code = 'not_on_whatsapp'");
        wa_settle_pass();
        $this->assertSame(970, $this->available(), 'three sent messages cost 30, the failed one is released');
        $this->assertSame(30, wa_campaign_counts($r['id'])['cost']);
        $this->assertSame('completed', wa_campaign_find($this->user(), $r['id'])['status']);
        wa_settle_pass();
        $this->assertSame(970, $this->available(), 'settling twice changes nothing');
    }

    public function testEachKindHasItsPriceAndACustomersOwnPriceWins(): void
    {
        $cost = fn(array $o): int => wa_campaign_create($this->user(), $o + ['content' => 'x', 'recipients' => ['989121111111']])['cost'];
        $this->assertSame(5, $cost(['kind' => 'otp']));
        $this->assertSame(10, $cost(['kind' => 'notify']));
        $this->assertSame(20, $cost(['media' => ['path' => 'u1/x.jpg', 'name' => 'x.jpg', 'kind' => 'photo']]));
        db()->prepare('UPDATE ellsms_wa_user_settings SET price_otp = 0 WHERE user_id = ?')->execute([$this->userId]);
        $this->assertSame(0, $cost(['kind' => 'otp']));
    }

    public function testInsufficientCreditLeavesNothingBehindEvenInsideATransaction(): void
    {
        db()->prepare('UPDATE ellsms_wa_user_settings SET price_text = 2000 WHERE user_id = ?')->execute([$this->userId]);
        $r = wa_campaign_create($this->user(), ['content' => 'x', 'recipients' => ['989121111111']]);
        $this->assertSame('insufficient_credit', $r['code']);
        $this->assertSame(1000, $this->available());
        $this->assertSame(0, (int)db()->query('SELECT COUNT(*) FROM ellsms_wa_campaigns WHERE user_id = ' . $this->userId)->fetchColumn());
    }

    public function testPromotionalAndLargeSendsNeedTheAcknowledgement(): void
    {
        $phones = array_map(static fn(int $i): string => '9891300' . str_pad((string)$i, 5, '0', STR_PAD_LEFT), range(1, 31));
        $this->assertSame('ack_required', wa_campaign_create($this->user(), ['kind' => 'promo', 'content' => 'x', 'recipients' => ['989121111111']])['code']);
        $this->assertSame('ack_required', wa_campaign_create($this->user(), ['content' => 'x', 'recipients' => $phones])['code']);
        $this->assertTrue(wa_campaign_create($this->user(), ['content' => 'x', 'recipients' => $phones, 'acknowledged' => true])['ok']);
    }

    public function testMessagesNobodyCanSendFailUncharged(): void
    {
        $stuck = wa_campaign_create($this->user(), ['content' => 'x', 'recipients' => ['989121111111']])['id'];
        db()->exec("UPDATE ellsms_wa_messages SET status = 'sending', claimed_at = '2000-01-01' WHERE campaign_id = {$stuck}");
        $otp = wa_campaign_create($this->user(), ['kind' => 'otp', 'content' => 'x', 'recipients' => ['989121111111']])['id'];
        db()->exec("UPDATE ellsms_wa_messages SET created_at = '2000-01-01' WHERE campaign_id = {$otp}");
        $waiting = wa_campaign_create($this->user(), ['content' => 'x', 'recipients' => ['989121111111']])['id'];
        db()->exec("UPDATE ellsms_wa_messages SET created_at = '2000-01-01' WHERE campaign_id = {$waiting}");
        $pinned = wa_campaign_create($this->user(), ['content' => 'x', 'recipients' => ['989121111111'], 'account_id' => $this->accountId])['id'];
        wa_settle_pass();
        $this->assertSame('interrupted', $this->message($stuck)['error_code']);
        $this->assertSame('no_account', $this->message($otp)['error_code']);
        $this->assertSame('queued', $this->message($waiting)['status'], 'a linked number may still send it');
        db()->exec("UPDATE ellsms_wa_accounts SET status = 'disconnected', loss_notified = 1, disconnected_at = '2000-01-02' WHERE id = {$this->accountId}");
        wa_settle_pass();
        $this->assertSame('no_account', $this->message($waiting)['error_code']);
        $this->assertSame('no_account', $this->message($pinned)['error_code']);
        $this->assertSame(1000, $this->available());
    }

    public function testCancelReleasesWhatWasNotSent(): void
    {
        $r = wa_campaign_create($this->user(), ['content' => 'x', 'recipients' => ['989121111111', '989122222222']]);
        $this->mark($r['id'], '989121111111', 'sent');
        $this->assertFalse(wa_campaign_cancel(['id' => $this->makeUser(), 'role' => 'user'], $r['id']), 'not another customer');
        $this->assertTrue(wa_campaign_cancel($this->user(), $r['id']));
        wa_settle_pass();
        $this->assertSame(990, $this->available());
        $this->assertSame('cancelled', wa_campaign_find($this->user(), $r['id'])['status']);
    }

    public function testWebhooksReportEveryStateOnceAndInOrder(): void
    {
        db()->prepare('INSERT INTO ellsms_organizations (name, slug, created_by_user_id) VALUES (?,?,?)')->execute(['wa org', 'wa-org-' . bin2hex(random_bytes(4)), $this->userId]);
        $orgId = (int)db()->lastInsertId();
        db()->prepare("INSERT INTO ellsms_webhook_endpoints (organization_id, url, description, secret_ciphertext, secret_nonce, secret_tag, enabled, event_types_json, created_by_user_id)
                       VALUES (?, 'https://example.com/hook', 'wa', 'x', 'x', 'x', 1, ?, ?)")
            ->execute([$orgId, json_encode(['whatsapp.message.sent', 'whatsapp.message.delivered', 'whatsapp.message.read', 'whatsapp.message.failed']), $this->userId]);
        webhook_subscriptions_cache_reset();
        $r = wa_campaign_create($this->user($orgId), ['content' => 'x', 'recipients' => ['989121111111', '989122222222', '989123333333']]);
        $this->mark($r['id'], '989121111111', 'read');
        $this->mark($r['id'], '989122222222', 'sent');
        $this->mark($r['id'], '989123333333', 'failed');
        wa_settle_pass();
        $this->mark($r['id'], '989122222222', 'delivered');
        wa_settle_pass();
        wa_settle_pass();
        $events = db()->query("SELECT CONCAT(resource_id - {$r['message_ids'][0]}, ':', event_type) FROM ellsms_webhook_events WHERE organization_id = {$orgId} ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['0:whatsapp.message.sent', '0:whatsapp.message.delivered', '0:whatsapp.message.read', '1:whatsapp.message.sent',
                           '2:whatsapp.message.failed', '1:whatsapp.message.delivered'], $events);
    }

    public function testTheCopyOfAnSmsSkipsUnsubscribedNumbersExceptForAnOtp(): void
    {
        set_setting('line_optout_enabled', '1');
        line_optout_settings_reset();
        db()->prepare('INSERT INTO ellsms_line_optouts (originator, mobile) VALUES (?, ?)')->execute([self::DEFAULT_ORIGINATOR, '989122222222']);
        $r = wa_copy_send($this->user(), self::DEFAULT_ORIGINATOR, ['989121111111', '989122222222'], 'سلام');
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertSame(1, $r['count']);
        $this->assertSame('sms', wa_campaign_find($this->user(), $r['id'])['source']);
        $this->assertSame(1, wa_copy_send($this->user(), self::DEFAULT_ORIGINATOR, ['989122222222'], 'کد ۱', ['kind' => 'otp'])['count']);
        line_optout_settings_reset();
    }

    public function testTheSendFormIsRefusedBeforeAnythingIsSent(): void
    {
        $this->assertNull(wa_copy_form_error(5000, true), 'not ticked');
        $_POST = ['whatsapp' => '1'];
        $this->assertNull(wa_copy_form_error(30));
        $this->assertNotNull(wa_copy_form_error(31));
        $_POST['whatsapp_ack'] = '1';
        $this->assertNull(wa_copy_form_error(31));
        $this->assertNotNull(wa_copy_form_error(import_sync_max_recipients() + 1, true), 'a file import is still to be confirmed');
    }

    public function testAScheduledSendGoesToWhatsAppOncePerRun(): void
    {
        $_POST = ['whatsapp' => '1'];
        wa_schedule_attach(987654, 'یادآوری');
        $schedule = ['id' => 987654, 'run_count' => 0, 'originator' => self::DEFAULT_ORIGINATOR];
        $count = fn(): int => (int)db()->query('SELECT COUNT(*) FROM ellsms_wa_campaigns WHERE user_id = ' . $this->userId)->fetchColumn();
        wa_schedule_sent($schedule, $this->user(), ['989121111111']);
        wa_schedule_sent($schedule, $this->user(), ['989121111111']);
        $this->assertSame(1, $count(), 'a repeated run of the same occurrence adds nothing');
        wa_schedule_sent(['run_count' => 1] + $schedule, $this->user(), ['989121111111']);
        $this->assertSame(2, $count());
        wa_schedule_sent(['id' => 987655] + $schedule, $this->user(), ['989121111111']);
        $this->assertSame(2, $count(), 'a schedule without the option is left alone');
    }

    public function testLinkingRespectsTheNumberLimitAndExpires(): void
    {
        $this->assertFalse(wa_link_start($this->user())['ok'], 'one number allowed and one already linked');
        db()->prepare('UPDATE ellsms_wa_user_settings SET max_accounts = 2 WHERE user_id = ?')->execute([$this->userId]);
        $first = wa_link_start($this->user())['id'];
        $second = wa_link_start($this->user())['id'];
        $this->assertSame('expired', wa_link_find($this->userId, $first)['state'], 'a new attempt replaces the old one');
        $this->assertSame('requested', wa_link_find($this->userId, $second)['state']);
        $this->assertNull(wa_link_find($this->makeUser(), $second), 'only its owner sees the QR');
        db()->exec("UPDATE ellsms_wa_link_requests SET state = 'qr', qr = 'secret', expires_at = '2000-01-01' WHERE id = {$second}");
        $expired = wa_link_find($this->userId, $second);
        $this->assertSame(['expired', null], [$expired['state'], $expired['qr']]);
    }

    public function testTheOwnerIsToldOnceWhenANumberIsLost(): void
    {
        db()->exec("UPDATE ellsms_wa_accounts SET status = 'disconnected', creds_enc = NULL WHERE id = {$this->accountId}");
        wa_settle_pass();
        wa_settle_pass();
        $this->assertSame(1, notification_count($this->userId));
        $this->assertTrue(wa_account_forget($this->userId, $this->accountId, $this->userId));
    }
}
