<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HttpServer.php';

/** «ریست محدودیت ورود» on /users.php: one click clears one user's sign-in limits, and only theirs. */
final class LoginLimitsResetHttpTest extends TestCase
{
    use HttpServer;

    private int $adminId = 0;
    private int $userId = 0;
    private int $otherId = 0;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->adminId = $this->commitUser('limadm_', true);
        $this->userId = $this->commitUser('limusr_', false);
        $this->otherId = $this->commitUser('limusr_', false);
        $this->startServer(24100);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        foreach ([$this->userId, $this->otherId] as $id) {
            if ($id > 0) login_limits_reset($id, $this->username($id));
        }
    }

    private function username(int $id): string
    {
        return backend_usernames_by_ids([$id])[$id];
    }

    private function lock(int $id): void
    {
        foreach (array_combine(login_limit_buckets($id, $this->username($id)), login_limit_kinds()) as $bucket => [$max]) {
            for ($i = 0; $i < $max; $i++) rate_limit_hit($bucket, $max, 900);
        }
    }

    private function lockedBuckets(int $id): int
    {
        return count(array_intersect_key(login_limits_reached(), array_flip(login_limit_buckets($id, $this->username($id)))));
    }

    /** @param array<string,string|int> $fields */
    private function reset(string $session, array $fields = []): void
    {
        preg_match('/name="_csrf" value="([^"]+)"/', $this->request('GET', '/users.php', $session)['body'], $csrf);
        $this->request('POST', '/users.php', $session, ['_csrf' => $csrf[1] ?? '', 'do' => 'login_limits_reset', 'id' => $this->userId] + $fields);
    }

    public function testOneClickUnlocksThatUserOnly(): void
    {
        $this->lock($this->userId);
        $this->lock($this->otherId);
        $this->assertSame(5, $this->lockedBuckets($this->userId));
        $this->assertGreaterThan(0, twofa_resend_wait($this->userId));

        $admin = $this->sessionFor($this->adminId);
        $this->assertStringContainsString('ورود قفل است — رفع قفل', $this->request('GET', '/users.php', $admin)['body']);
        $this->assertStringContainsString('ورود قفل است', $this->request('GET', '/users.php?edit=' . $this->userId, $admin)['body']);

        $this->reset($admin);
        $this->assertSame(0, $this->lockedBuckets($this->userId));
        $this->assertSame(0, twofa_resend_wait($this->userId));
        $this->assertTrue(twofa_resend_take($this->userId));
        $this->assertSame(5, $this->lockedBuckets($this->otherId), 'another user stays locked');
        $this->assertStringNotContainsString('ورود قفل است', $this->request('GET', '/users.php?edit=' . $this->userId, $admin)['body']);

        $st = db()->prepare("SELECT COUNT(*) FROM ellsms_audit_log WHERE user_id = ? AND action = 'user.login_limits_reset'");
        $st->execute([$this->adminId]);
        $this->assertSame(1, (int)$st->fetchColumn());
    }

    public function testACustomerCannotResetIt(): void
    {
        $this->lock($this->userId);
        $this->reset($this->sessionFor($this->userId));
        $this->assertSame(5, $this->lockedBuckets($this->userId));
    }
}
