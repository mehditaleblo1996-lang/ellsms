<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HttpServer.php';

/** The two forms of app/MobileChange.php: «حساب کاربری» (code first) and /users.php (admin, at once). */
final class MobileChangeHttpTest extends TestCase
{
    use HttpServer;

    private int $adminId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->adminId = $this->commitUser('mobadm_', true);
        $this->userId = $this->commitUser('mobusr_', false);
        db()->prepare('UPDATE user_ SET mobile = ? WHERE id = ?')->execute(['989121240001', $this->userId]);
        set_setting('mobile_change_enabled', '1');
        $this->startServer(24400);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        set_setting('mobile_change_enabled', '');
    }

    private function mobile(): string
    {
        return (string)backend_find_user_login_state_by_id($this->userId)['mobile'];
    }

    private function post(string $page, string $session, array $fields): array
    {
        preg_match('/name="_csrf" value="([^"]+)"/', $this->request('GET', '/profile.php', $session)['body'], $csrf);
        return $this->request('POST', $page, $session, ['_csrf' => $csrf[1] ?? ''] + $fields);
    }

    public function testAnAdminChangesItAtOnceAndACustomerCannotUseThatForm(): void
    {
        $fields = ['do' => 'mobile', 'id' => $this->userId, 'back' => '1', 'value' => '09121240002'];
        $this->post('/users.php', $this->sessionFor($this->userId), $fields);
        $this->assertSame('989121240001', $this->mobile());

        $admin = $this->sessionFor($this->adminId);
        $this->assertStringContainsString('aria-label="ویرایش موبایل"', $this->request('GET', '/users.php?edit=' . $this->userId, $admin)['body']);
        $this->assertSame(302, $this->post('/users.php', $admin, $fields)['code']);
        $this->assertSame('989121240002', $this->mobile());
    }

    public function testItIsOffUntilAnAdminSwitchesItOnAndThenOnlyForUsers(): void
    {
        set_setting('mobile_change_enabled', '');
        $this->assertFalse(mobile_change_self_enabled(), 'off by default');
        $user = $this->sessionFor($this->userId);
        $admin = $this->sessionFor($this->adminId);
        $this->post('/settings.php', $user, ['do' => 'mobile_change', 'mobile_change_enabled' => '1']);
        $this->assertFalse(mobile_change_self_enabled(), 'a customer cannot switch it');

        $page = $this->request('GET', '/profile.php', $user)['body'];
        $this->assertStringContainsString(MOBILE_CHANGE_OFF_MESSAGE, $page);
        $this->assertStringNotContainsString('value="mobile_change_start"', $page);

        // A code already on its way no longer works either.
        $pending = ['user_id' => $this->userId, 'old' => '989121240001', 'new' => '989121240003',
                    'code_hash' => hash('sha256', '123456'), 'expires_at' => time() + 100, 'attempts' => 0];
        file_put_contents($this->sessionDir . '/sess_' . $user, 'mobile_change|' . serialize($pending), FILE_APPEND);
        $this->post('/profile.php', $user, ['do' => 'mobile_change_confirm', 'code' => '123456']);
        $this->assertSame('989121240001', $this->mobile());

        $this->post('/users.php', $admin, ['do' => 'mobile', 'id' => $this->userId, 'value' => '09121240002']);
        $this->assertSame('989121240002', $this->mobile());

        $this->post('/settings.php', $admin, ['do' => 'mobile_change', 'mobile_change_enabled' => '1']);
        $this->assertStringContainsString('value="mobile_change_start"', $this->request('GET', '/profile.php', $user)['body']);

        $this->post('/settings.php', $admin, ['do' => 'mobile_change']);
        $this->assertFalse(mobile_change_self_enabled());
    }

    public function testThePencilSavesInPlaceAndRecordsWho(): void
    {
        $admin = $this->sessionFor($this->adminId);
        $email = 'new' . $this->userId . '@example.com';
        $save = fn(string $do, string $value): array => json_decode($this->post('/users.php', $admin,
            ['do' => $do, 'id' => $this->userId, 'value' => $value, 'ajax' => '1'])['body'], true);

        $this->assertSame([true, '989121240005'], [($r = $save('mobile', '۰۹۱۲۱۲۴۰۰۰۵'))['ok'], $r['value']]);
        $this->assertSame([true, $email], [($r = $save('email', " {$email} "))['ok'], $r['value']]);
        $this->assertSame([false, $email], [($r = $save('email', 'not-an-email'))['ok'], $r['value']]);
        $this->assertFalse($save('email', $email)['ok']);

        $st = db()->prepare("SELECT action, details FROM ellsms_audit_log WHERE user_id = ? AND action IN ('user.mobile_change', 'user.email_change') ORDER BY id");
        $st->execute([$this->adminId]);
        $this->assertSame(['user.mobile_change' => "#{$this->userId} 989121240001 -> 989121240005", 'user.email_change' => "#{$this->userId}  -> {$email}"],
            $st->fetchAll(\PDO::FETCH_KEY_PAIR));

        $this->post('/users.php', $this->sessionFor($this->userId), ['do' => 'email', 'id' => $this->userId, 'value' => 'x@example.com', 'ajax' => '1']);
        $this->assertSame($email, backend_find_user_by_id($this->userId)['email'], 'a customer cannot');
    }

    public function testTheUserConfirmsWithTheCode(): void
    {
        $session = $this->sessionFor($this->userId);
        $this->assertStringContainsString('ارسال کد به شماره‌ی فعلی', $this->request('GET', '/profile.php', $session)['body']);

        $pending = ['user_id' => $this->userId, 'old' => '989121240001', 'new' => '989121240003',
                    'code_hash' => hash('sha256', '123456'), 'expires_at' => time() + 100, 'attempts' => 0];
        file_put_contents($this->sessionDir . '/sess_' . $session, 'mobile_change|' . serialize($pending), FILE_APPEND);
        $page = $this->request('GET', '/profile.php', $session)['body'];
        $this->assertStringContainsString('value="mobile_change_confirm"', $page);
        $this->assertStringContainsString('09121240003', $page);

        $this->post('/profile.php', $session, ['do' => 'mobile_change_confirm', 'code' => '654321']);
        $this->assertSame('989121240001', $this->mobile());
        $this->post('/profile.php', $session, ['do' => 'mobile_change_confirm', 'code' => '123456']);
        $this->assertSame('989121240003', $this->mobile());
    }
}
