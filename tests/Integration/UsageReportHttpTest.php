<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/** «ریز مصرف» (public/usage.php) over real HTTP: both tabs, the archive part, and whose account is shown. */
final class UsageReportHttpTest extends TestCase
{
    use HttpServer;

    /** @var array<string,int> */
    private array $ids = [];

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->ids = ['admin' => $this->commitUser('usadmin', true), 'one' => $this->commitUser('usone', false), 'two' => $this->commitUser('ustwo', false)];
        foreach (['one' => 654321, 'two' => 987654] as $who => $amount) {
            wallet_credit($this->ids[$who], $amount, 'purchase', 'payment', '1', 'ushttp:c:' . $this->ids[$who]);
            wallet_debit($this->ids[$who], 4321, 'sms_debit', 'direct_send', 'x' . $this->ids[$who], 'ushttp:d:' . $this->ids[$who], null, ['sent' => 5]);
        }
        $this->startServer(20300);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        foreach ($this->ids as $id) {
            foreach (['ellsms_wallet_transactions', 'ellsms_wallet_accounts', 'ellsms_usage_months', 'ellsms_user_menu_overrides', 'ellsms_audit_log', 'ellsms_meta'] as $table) {
                db()->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$id]);
            }
            db()->prepare('DELETE FROM user_ WHERE id = ?')->execute([$id]);
        }
    }

    private function get(string $path, string $who): array
    {
        return $this->request('GET', $path, $this->sessionFor($this->ids[$who]));
    }

    public function testACustomerSeesOnlyItsOwnUsageAndMovements(): void
    {
        $r = $this->get('/usage.php?user_id=' . $this->ids['two'], 'one');
        $this->assertSame(200, $r['code'], substr($r['body'], 0, 300));
        $this->assertStringContainsString('۴,۳۲۱', $r['body']);
        $this->assertStringContainsString('۵ پیامک', $r['body']);
        $this->assertStringContainsString('data-lazy-part="history"', $r['body']);
        $this->assertStringContainsString('href="/usage.php"', $r['body'], 'the menu links the page');
        $this->assertStringNotContainsString('واتس‌اپ', $r['body']);

        $money = $this->get('/usage.php?tab=money&user_id=' . $this->ids['two'], 'one');
        $this->assertStringContainsString('۶۵۴,۳۲۱', $money['body']);
        $this->assertStringContainsString('۶۵۰,۰۰۰', $money['body'], 'the balance after the send');
        $this->assertStringNotContainsString('۹۸۷,۶۵۴', $money['body']);
        $this->assertStringNotContainsString('رزرو ارسال‌های در جریان', $money['body']);

        $out = $this->get('/usage.php?tab=money&direction=out', 'one');
        $this->assertStringNotContainsString('<td>خرید اعتبار</td>', $out['body']);

        $part = $this->get('/usage.php?_part=history&user_id=' . $this->ids['two'], 'one');
        $this->assertStringContainsString('X-Lazy-Part: history', $part['headers']);
        $this->assertStringContainsString('ماه‌های قبل', $part['body']);
        $this->assertStringNotContainsString('user_id=', $part['body']);
    }

    public function testAnAdminPicksTheAccountAndAClosedMenuClosesThePage(): void
    {
        $this->assertStringContainsString('نام کاربری یا شناسه‌ی حساب را وارد کنید', $this->get('/usage.php', 'admin')['body']);
        $r = $this->get('/usage.php?tab=money&user_id=' . $this->ids['two'], 'admin');
        $this->assertStringContainsString('۹۸۷,۶۵۴', $r['body']);

        db()->prepare("INSERT INTO ellsms_user_menu_overrides (user_id, menu_key, mode) VALUES (?, 'financial_log', 'deny')")->execute([$this->ids['one']]);
        $this->assertSame(403, $this->get('/usage.php', 'one')['code']);
    }
}
