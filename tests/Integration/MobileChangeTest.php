<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * Changing an account's mobile (app/MobileChange.php). The SMS itself, and that it goes to the current number,
 * is covered by SharedOtpTest, which has a recording gateway.
 */
final class MobileChangeTest extends IntegrationTestCase
{
    private const OLD = '989121230001';
    private const NEW = '09121230002';

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        set_setting('mobile_change_enabled', '1');
        $this->userId = $this->makeUser();
        db()->prepare('UPDATE user_ SET mobile = ? WHERE id = ?')->execute([self::OLD, $this->userId]);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        parent::tearDown();
    }

    private function mobile(): string
    {
        return (string)backend_find_user_login_state_by_id($this->userId)['mobile'];
    }

    /** A pending change whose code is known, as mobile_change_start() leaves it. */
    private function pending(array $over = []): void
    {
        $_SESSION[MOBILE_CHANGE_SESSION_KEY] = $over + [
            'user_id' => $this->userId, 'old' => self::OLD, 'new' => '989121230002',
            'code_hash' => hash('sha256', '123456'), 'expires_at' => time() + 60, 'attempts' => 0,
        ];
    }

    public function testTheRightCodeSavesTheNumberOnce(): void
    {
        db()->prepare("INSERT INTO ellsms_2fa_codes (user_id, code_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 60 SECOND))")
            ->execute([$this->userId, hash('sha256', '777777')]);
        $this->pending();
        $this->assertTrue(mobile_change_confirm($this->userId, ' ۱۲۳۴۵۶ ')[0]);
        $this->assertSame('989121230002', $this->mobile());
        $this->assertFalse(verify_2fa_code($this->userId, '777777'), 'a sign-in code sent to the old number is dead');
        $this->assertFalse(mobile_change_confirm($this->userId, '123456')[0]);
        $st = db()->prepare("SELECT details FROM ellsms_audit_log WHERE user_id = ? AND action = 'mobile.change'");
        $st->execute([$this->userId]);
        $this->assertSame([self::OLD . ' -> 989121230002'], $st->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testWrongCodesEndTheRequest(): void
    {
        $this->pending();
        for ($i = 0; $i < TWOFA_MAX_ATTEMPTS; $i++) {
            $this->assertFalse(mobile_change_confirm($this->userId, '000000')[0]);
        }
        $this->assertFalse(mobile_change_confirm($this->userId, '123456')[0], 'even the right code is refused now');
        $this->assertSame(self::OLD, $this->mobile());
    }

    public function testGuessesAreLimitedAcrossSessions(): void
    {
        [$max] = twofa_limit('verify');
        for ($i = 0; $i < $max; $i++) {
            $this->pending();
            mobile_change_confirm($this->userId, '000000');
        }
        $this->pending();
        $this->assertFalse(mobile_change_confirm($this->userId, '123456')[0]);
        $this->assertSame(self::OLD, $this->mobile());
    }

    public function testAnExpiredOrForeignOrOutdatedRequestIsRefused(): void
    {
        $this->pending(['expires_at' => time() - 1]);
        $this->assertFalse(mobile_change_confirm($this->userId, '123456')[0]);
        $this->pending(['user_id' => $this->userId + 1]);
        $this->assertFalse(mobile_change_confirm($this->userId, '123456')[0]);
        $this->pending(['old' => '989120000000']);
        $this->assertFalse(mobile_change_confirm($this->userId, '123456')[0]);
        $this->assertSame(self::OLD, $this->mobile());
    }

    public function testBadInputSendsNothing(): void
    {
        foreach ([['0212345678', '0212345678'], [self::NEW, '09121230003'], ['0912 123 0001', '+989121230001']] as [$new, $repeat]) {
            $this->assertFalse(mobile_change_start($this->userId, $new, $repeat)[0]);
        }
        db()->prepare("UPDATE user_ SET mobile = '' WHERE id = ?")->execute([$this->userId]);
        $this->assertFalse(mobile_change_start($this->userId, self::NEW, self::NEW)[0], 'no current number to prove');
        $this->assertNull(mobile_change_pending($this->userId));
        $this->assertSame(0, rate_limit_wait(rate_limit_bucket('mobile_change_send', 'user', (string)$this->userId), 1, 60));
    }

    public function testAnAdminSetsItWithoutACode(): void
    {
        $admin = $this->makeUser(['is_admin' => 1]);
        $this->assertFalse(mobile_change_by_admin($admin, $this->userId, '123')[0]);
        $this->assertFalse(mobile_change_by_admin($admin, $this->userId, self::OLD)[0]);
        $this->assertTrue(mobile_change_by_admin($admin, $this->userId, '۰۹۱۲۱۲۳۰۰۰۲')[0]);
        $this->assertSame('989121230002', $this->mobile());
        $st = db()->prepare("SELECT details FROM ellsms_audit_log WHERE user_id = ? AND action = 'user.mobile_change'");
        $st->execute([$admin]);
        $this->assertSame(["#{$this->userId} " . self::OLD . ' -> 989121230002'], $st->fetchAll(\PDO::FETCH_COLUMN));
    }
}
