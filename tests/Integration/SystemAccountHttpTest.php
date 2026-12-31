<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HttpServer.php';

/** /admin/system-account: only platform admins; charging and choosing the line of the system account. */
final class SystemAccountHttpTest extends TestCase
{
    use HttpServer;

    private const LINE = '5000778899';
    private int $adminId = 0;
    private int $customerId = 0;
    private int $balanceBefore = 0;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->adminId = $this->commitUser('sysacc_', true);
        $this->customerId = $this->commitUser('sysacc_', false);
        $this->balanceBefore = wallet_balance(SYSTEM_ACCOUNT_ID)['available'];
        $this->startServer(22000);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        set_setting('system_sms_originator', '');
        db()->prepare('DELETE FROM ellsms_numbers WHERE number = ?')->execute([self::LINE]);
        db()->prepare('DELETE FROM ellsms_wallet_transactions WHERE user_id = 0 AND actor_user_id = ?')->execute([$this->adminId]);
        db()->prepare('UPDATE ellsms_wallet_accounts SET available_balance = ? WHERE user_id = 0')->execute([$this->balanceBefore]);
    }

    /** @return array<string,string> the page's hidden fields */
    private function fields(string $session): array
    {
        $body = $this->request('GET', '/system-account.php', $session)['body'];
        $this->assertSame(1, preg_match('/name="_csrf" value="([^"]+)"/', $body, $csrf));
        $this->assertSame(1, preg_match('/name="token" value="([0-9a-f]{32})"/', $body, $token));
        return ['_csrf' => $csrf[1], 'token' => $token[1]];
    }

    private function balance(): int
    {
        return wallet_balance(SYSTEM_ACCOUNT_ID)['available'] - $this->balanceBefore;
    }

    public function testACustomerCannotOpenIt(): void
    {
        $response = $this->request('GET', '/system-account.php', $this->sessionFor($this->customerId));
        $this->assertNotSame(200, $response['code']);
        $this->assertStringNotContainsString('شارژ حساب', $response['body']);
    }

    public function testAnAdminChargesTheAccountOncePerForm(): void
    {
        $admin = $this->sessionFor($this->adminId);
        $post = $this->fields($admin) + ['do' => 'credit', 'amount' => '۲۵۰,۰۰۰', 'direction' => 'in', 'reason' => 'SYSACC-REASON'];
        $this->request('POST', '/system-account.php', $admin, $post);
        $this->request('POST', '/system-account.php', $admin, $post);
        $this->assertSame(250000, $this->balance(), 'a repeated submit charges once');

        $this->request('POST', '/system-account.php', $admin, $this->fields($admin) + ['do' => 'credit', 'amount' => '50000', 'direction' => 'out']);
        $this->assertSame(200000, $this->balance());
        $this->request('POST', '/system-account.php', $admin, $this->fields($admin) + ['do' => 'credit', 'amount' => '0', 'direction' => 'in']);
        $this->assertSame(200000, $this->balance());

        $this->assertStringContainsString('SYSACC-REASON', $this->request('GET', '/system-account.php', $admin)['body']);
        $ledger = $this->request('GET', '/financial-log.php?username=' . rawurlencode(SYSTEM_ACCOUNT_NAME), $admin)['body'];
        $this->assertStringContainsString('SYSACC-REASON', $ledger);
        $this->assertStringNotContainsString('SYSACC-REASON', $this->request('GET', '/financial-log.php?username=no-such-user', $admin)['body']);
    }

    public function testItsOwnLineIsNeverACustomersLine(): void
    {
        $admin = $this->sessionFor($this->adminId);
        db()->prepare('INSERT INTO ellsms_numbers (number, label, assigned_user_id) VALUES (?, ?, ?)')->execute([self::LINE, 'sys', $this->customerId]);
        $id = (int)db()->lastInsertId();
        $save = fn() => $this->request('POST', '/system-account.php', $admin, $this->fields($admin) + ['do' => 'line', 'line' => self::LINE]);

        $save();
        $this->assertNotSame(self::LINE, setting_fresh('system_sms_originator', ''), 'refused while a customer has it');

        db()->prepare('UPDATE ellsms_numbers SET assigned_user_id = NULL WHERE id = ?')->execute([$id]);
        $save();
        $this->assertSame(self::LINE, setting_fresh('system_sms_originator', ''));
        $this->assertSame(self::LINE, system_account_line());

        $this->request('POST', '/numbers.php', $admin, $this->fields($admin) + ['do' => 'assign', 'id' => $id, 'user_id' => $this->customerId]);
        $this->request('POST', '/numbers.php', $admin, $this->fields($admin) + ['do' => 'share_add', 'id' => $id, 'user_id' => $this->customerId]);
        $st = db()->prepare('SELECT assigned_user_id, (SELECT COUNT(*) FROM ellsms_number_shares WHERE number_id = n.id) AS shares FROM ellsms_numbers n WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        $this->assertNull($row['assigned_user_id']);
        $this->assertSame(0, (int)$row['shares']);
    }
}
