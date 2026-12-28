<?php

declare(strict_types=1);

namespace Tests\Integration;

require_once dirname(__DIR__, 2) . '/app/LoginAlerts.php';

/** The Telegram message for every panel sign-in (app/LoginAlerts.php). */
final class LoginAlertsTest extends IntegrationTestCase
{
    /** @var list<string> */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        db()->prepare('DELETE FROM ellsms_settings WHERE skey IN (?, ?)')->execute(['login_alerts_enabled', LOGIN_ALERT_CURSOR]);
        $this->messages = [];
    }

    private function signIn(int $userId, string $action = 'login', string $ip = '203.0.113.7'): void
    {
        db()->prepare('INSERT INTO ellsms_audit_log (user_id, action, details, ip, created_at) VALUES (?, ?, ?, ?, NOW() - INTERVAL 5 SECOND)')
            ->execute([$userId, $action, '', $ip]);
    }

    private function pass(bool $ok = true): array
    {
        return login_alerts_run(function (string $text) use ($ok): array {
            $this->messages[] = $text;
            return [$ok, $ok ? 'ok' : 'unreachable'];
        });
    }

    public function testTheFirstRunSendsNoOldSignIns(): void
    {
        $this->signIn($this->makeUser());
        $this->assertSame(0, $this->pass()['sent']);
        $this->assertSame([], $this->messages);
    }

    public function testASignInIsAnnouncedOnceWithItsUserAndIp(): void
    {
        $user = $this->makeUser();
        $this->pass();
        $this->signIn($user, 'login_2fa', '198.51.100.23');
        $this->signIn($user, 'contacts.add');

        $this->assertSame(1, $this->pass()['sent']);
        $this->assertStringContainsString('198.51.100.23', $this->messages[0]);
        $this->assertStringContainsString((string)backend_users_by_ids([$user])[$user]['username'], $this->messages[0]);

        $this->pass();
        $this->assertCount(1, $this->messages, 'not repeated');
    }

    public function testAMessageTelegramRefusedIsSentAtTheNextRun(): void
    {
        $user = $this->makeUser();
        $this->pass();
        $this->signIn($user);
        $this->assertFalse($this->pass(false)['ok']);
        $this->assertSame(1, $this->pass()['sent']);
        $this->assertSame($this->messages[0], $this->messages[1]);
    }

    public function testManySignInsShareMessagesAndNoneIsLost(): void
    {
        $user = $this->makeUser();
        $this->pass();
        $total = LOGIN_ALERT_PER_MESSAGE * LOGIN_ALERT_MESSAGES_PER_RUN + 3;
        for ($i = 0; $i < $total; $i++) {
            $this->signIn($user, 'mobile.login');
        }
        $this->assertSame($total - 3, $this->pass()['sent']);
        $this->assertCount(LOGIN_ALERT_MESSAGES_PER_RUN, $this->messages);
        $this->assertSame(3, $this->pass()['sent']);
    }

    public function testNothingIsSentWhileOffNorAfterwardsForThatTime(): void
    {
        $user = $this->makeUser();
        $this->pass();
        set_setting('login_alerts_enabled', '0');
        $this->signIn($user);
        $this->pass();
        set_setting('login_alerts_enabled', '1');
        $this->pass();
        $this->assertSame([], $this->messages);
    }
}
