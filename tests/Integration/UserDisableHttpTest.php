<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

/** «لغو دسترسی» keeps the account in the admin's list as «غیرفعال», and «فعال‌سازی دوباره» undoes it. */
final class UserDisableHttpTest extends TestCase
{
    use HttpServer;

    private int $adminId = 0;
    private int $userId = 0;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->adminId = $this->commitUser('disadm_', true);
        $this->userId = $this->commitUser('disusr_', false);
        $this->startServer(23800);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        foreach ([$this->adminId, $this->userId] as $id) {
            if ($id === 0) continue;
            foreach (['ellsms_audit_log', 'ellsms_customer_accounts', 'ellsms_wallet_accounts', 'ellsms_meta'] as $table) {
                db()->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$id]);
            }
            db()->prepare('DELETE FROM user_ WHERE id = ?')->execute([$id]);
        }
    }

    /** The user's row in the list, from the page itself. */
    private function row(string $sid): string
    {
        $page = $this->request('GET', '/users.php', $sid);
        self::assertSame(200, $page['code']);
        $name = backend_usernames_by_ids([$this->userId])[$this->userId];
        foreach (explode('<tr', $page['body']) as $row) {
            if (str_contains($row, '<td>' . $name . '</td>')) return explode('</tr>', $row)[0];
        }
        self::fail('the account is not in the list');
    }

    private function act(string $sid, string $do): void
    {
        $page = $this->request('GET', '/users.php', $sid);
        self::assertSame(1, preg_match('/name="([^"]*csrf[^"]*)" value="([^"]+)"/', $page['body'], $m));
        $this->request('POST', '/users.php', $sid, [$m[1] => $m[2], 'do' => $do, 'id' => $this->userId]);
    }

    private function access(): int
    {
        $st = db()->prepare('SELECT panel_access FROM ellsms_meta WHERE user_id = ?');
        $st->execute([$this->userId]);
        return (int)$st->fetchColumn();
    }

    public function testDisabledUserStaysInTheListAndCanBeEnabledAgain(): void
    {
        $sid = $this->sessionFor($this->adminId);
        self::assertStringContainsString('value="revoke"', $this->row($sid));

        $this->act($sid, 'revoke');
        self::assertSame(0, $this->access());
        $row = $this->row($sid);
        self::assertStringContainsString('دسترسی این حساب لغو شده است">غیرفعال<', $row);
        self::assertStringContainsString('value="restore_access"', $row);
        self::assertStringNotContainsString('value="revoke"', $row);
        self::assertStringNotContainsString('?edit=', $row);
        self::assertStringNotContainsString('impersonate.php', $row);

        // Still closed: the disabled user's own session does not open the panel.
        self::assertNotSame(200, $this->request('GET', '/send.php', $this->sessionFor($this->userId))['code']);

        // A customer cannot enable an account.
        $this->request('POST', '/users.php', $this->sessionFor($this->userId), ['do' => 'restore_access', 'id' => $this->userId]);
        self::assertSame(0, $this->access());

        $this->act($sid, 'restore_access');
        self::assertSame(1, $this->access());
        self::assertStringContainsString('value="revoke"', $this->row($sid));
    }

    public function testSuspendedUserIsShownAsSuspended(): void
    {
        db()->prepare("INSERT INTO ellsms_customer_accounts (user_id, customer_type, level, suspended) VALUES (?, 'normal', 0, 1)")->execute([$this->userId]);
        self::assertStringContainsString('>معلق<', $this->row($this->sessionFor($this->adminId)));
    }
}
