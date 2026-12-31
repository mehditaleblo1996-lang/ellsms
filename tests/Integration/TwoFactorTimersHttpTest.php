<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HttpServer.php';

/** The countdowns of /verify-2fa.php: the code's life, the next SMS, and when a reached limit opens again. */
final class TwoFactorTimersHttpTest extends TestCase
{
    use HttpServer;

    private int $userId = 0;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->userId = $this->commitUser('twofat_', false);
        db()->prepare('UPDATE ellsms_meta SET twofa_enabled = 1 WHERE user_id = ?')->execute([$this->userId]);
        $this->startServer(22600);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        db()->prepare('DELETE FROM ellsms_rate_limits WHERE bucket LIKE ?')->execute(['%:user:' . $this->userId]);
        db()->prepare('DELETE FROM ellsms_2fa_codes WHERE user_id = ?')->execute([$this->userId]);
    }

    /** A session that has passed the password step. */
    private function pending(int $sentSecondsAgo): string
    {
        $session = $this->sessionFor($this->userId);
        $file = $this->sessionDir . '/sess_' . $session;
        file_put_contents($file, 'twofa_uid|i:' . $this->userId . ';twofa_method|s:3:"sms";twofa_sent_at|i:' . (time() - $sentSecondsAgo) . ';');
        return $session;
    }

    private function code(int $ttl, int $attempts = 0): void
    {
        db()->prepare('INSERT INTO ellsms_2fa_codes (user_id, code_hash, expires_at, attempts) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?)')
            ->execute([$this->userId, hash('sha256', '123456'), $ttl, $attempts]);
    }

    private function hits(string $action, int $count, int $secondsAgo): void
    {
        for ($i = 0; $i < $count; $i++) {
            db()->prepare('INSERT INTO ellsms_rate_limits (bucket, created_at) VALUES (?, DATE_SUB(NOW(), INTERVAL ? SECOND))')
                ->execute([rate_limit_bucket($action, 'user', (string)$this->userId), $secondsAgo]);
        }
    }

    private function seconds(string $pattern, string $body): int
    {
        $this->assertSame(1, preg_match($pattern, $body, $m), $pattern);
        return (int)$m[1];
    }

    public function testThePageCountsDownTheCodeAndTheNextSms(): void
    {
        $this->code(170);
        $body = $this->request('GET', '/verify-2fa.php', $this->pending(10))['body'];
        $this->assertEqualsWithDelta(170, $this->seconds('/data-left="(\d+)" data-total="180"/', $body), 5);
        $this->assertEqualsWithDelta(50, $this->seconds('/data-otp-wait="(\d+)"/', $body), 5);
        $this->assertStringContainsString('فرصت وارد کردن کد', $body);
    }

    public function testAnExpiredOrSpentCodeIsNotCountedDown(): void
    {
        $this->code(170, TWOFA_MAX_ATTEMPTS);
        $body = $this->request('GET', '/verify-2fa.php', $this->pending(70))['body'];
        $this->assertStringContainsString('این کد دیگر معتبر نیست', $body);
        $this->assertStringNotContainsString('data-otp-wait', $body, 'a new code can be asked for');
    }

    public function testAReachedSmsLimitShowsWhenItOpensAndARefusedRequestDoesNotExtendIt(): void
    {
        $this->code(100);
        $this->hits('2fa_resend', 1, 3000);
        $this->hits('2fa_resend', 4, 1000);
        $session = $this->pending(80);
        $body = $this->request('GET', '/verify-2fa.php', $session)['body'];
        $this->assertEqualsWithDelta(600, $this->seconds('/data-otp-wait="(\d+)"/', $body), 5);

        $this->assertSame(1, preg_match('/name="_csrf" value="([^"]+)"/', $body, $csrf));
        for ($i = 0; $i < 3; $i++) {
            $body = $this->request('POST', '/verify-2fa.php', $session, ['_csrf' => $csrf[1], 'action' => 'resend'])['body'];
        }
        $this->assertStringContainsString('بیش از حد مجاز', $body);
        $this->assertEqualsWithDelta(600, $this->seconds('/data-otp-wait="(\d+)"/', $body), 10);
        $this->assertFalse(twofa_resend_take($this->userId));
    }

    public function testTooManyWrongCodesShowWhenEnteringOpensAgain(): void
    {
        $this->code(100);
        $this->hits('2fa_verify', 10, 300);
        $session = $this->pending(80);
        $body = $this->request('GET', '/verify-2fa.php', $session)['body'];
        $this->assertEqualsWithDelta(600, $this->seconds('/data-left="(\d+)" data-total="900"/', $body), 5);

        $this->assertSame(1, preg_match('/name="_csrf" value="([^"]+)"/', $body, $csrf));
        $body = $this->request('POST', '/verify-2fa.php', $session, ['_csrf' => $csrf[1], 'action' => 'verify', 'code' => '123456'])['body'];
        $this->assertStringContainsString('بیش از حد مجاز', $body, 'even the right code is refused while locked');
    }

    public function testTheLimitOpensExactlyWhenTheWaitEnds(): void
    {
        $bucket = rate_limit_bucket('2fa_resend', 'user', (string)$this->userId);
        $this->hits('2fa_resend', 4, 10);
        $this->assertSame(0, twofa_resend_wait($this->userId));
        $this->assertTrue(twofa_resend_take($this->userId));
        $this->assertGreaterThan(3500, twofa_resend_wait($this->userId));
        $this->assertSame(0, rate_limit_wait($bucket, 5, 5), 'only one hit is inside a 5-second window');
    }

    public function testAnAdminSetsTheLimitsAndTheyApplyToALockedUserAtOnce(): void
    {
        $keys = ['twofa_resend_max', 'twofa_resend_window_minutes', 'twofa_verify_max', 'twofa_verify_window_minutes'];
        $before = array_combine($keys, array_map(static fn(string $k): string => setting_fresh($k, '') ?? '', $keys));
        $admin = $this->sessionFor($this->commitUser('twofat_', true));
        $save = function (array $values) use ($admin): string {
            preg_match('/name="_csrf" value="([^"]+)"/', $this->request('GET', '/settings.php', $admin)['body'], $csrf);
            $this->request('POST', '/settings.php', $admin, ['_csrf' => $csrf[1], 'do' => 'twofa_limits'] + $values);
            return $this->request('GET', '/settings.php', $admin)['body'];
        };
        try {
            $this->code(100);
            $this->hits('2fa_resend', 5, 300);
            $session = $this->pending(80);
            $wait = fn(): int => $this->seconds('/data-otp-wait="(\d+)"/', $this->request('GET', '/verify-2fa.php', $session)['body']);
            $this->assertEqualsWithDelta(3300, $wait(), 5);

            $save(['twofa_resend_max' => '', 'twofa_resend_window_minutes' => '۱۰', 'twofa_verify_max' => '', 'twofa_verify_window_minutes' => '']);
            $this->assertEqualsWithDelta(300, $wait(), 5, 'a shorter window shortens a wait that has begun');

            $body = $save(['twofa_resend_max' => '6', 'twofa_resend_window_minutes' => '10', 'twofa_verify_max' => '4', 'twofa_verify_window_minutes' => '5']);
            $this->assertStringContainsString('ذخیره شد', $body);
            $this->assertStringNotContainsString('data-otp-wait', $this->request('GET', '/verify-2fa.php', $session)['body']);
            $this->hits('2fa_verify', 4, 60);
            $this->assertStringContainsString('data-total="300"', $this->request('GET', '/verify-2fa.php', $session)['body']);

            foreach ([['twofa_resend_max' => '0'], ['twofa_verify_max' => '1000'], ['twofa_resend_window_minutes' => '1441'], ['twofa_verify_window_minutes' => 'x']] as $bad) {
                $this->assertStringContainsString('خارج از بازه', $save($bad));
                $this->assertSame('6', setting_fresh('twofa_resend_max', ''));
            }
            $customer = $this->sessionFor($this->userId);
            $this->assertStringNotContainsString('twofa_resend_max', $this->request('GET', '/settings.php', $customer)['body']);
        } finally {
            foreach ($before as $key => $value) set_setting($key, $value);
        }
    }

    public function testTheSmsStatesTheRealValidity(): void
    {
        $this->assertSame('اعتبار کد: ۳ دقیقه', login_code_validity_text());
    }
}
