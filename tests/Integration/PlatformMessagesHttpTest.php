<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HttpServer.php';
require_once dirname(__DIR__, 2) . '/app/Reports/SentMessages.php';

/**
 * The platform's own SMS recorded under a customer — sign-in codes and low-credit alerts — are in the
 * admin's reports and never in the customer's: list, detail, status counts and channel filter.
 */
final class PlatformMessagesHttpTest extends TestCase
{
    use HttpServer;

    private int $adminId = 0;
    private int $customerId = 0;
    private int $organizationId = 0;
    /** @var array<string,int> */
    private array $attempts = [];
    private int $legacyId = 0;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->adminId = $this->commitUser('platmsg_', true);
        $this->customerId = $this->commitUser('platmsg_', false);
        $this->organizationId = (int)create_organization($this->customerId, 'Platform Messages Org')['organization_id'];

        $insert = db()->prepare("INSERT INTO ellsms_message_attempts
              (organization_id, user_id, reference_type, reference_id, status, destination, originator, content, send_channel, delivery_status, attempted_at)
            VALUES (?,?, 'direct_send', ?, 'accepted', '989121112233', '5000', ?, ?, 'sent', UTC_TIMESTAMP() - INTERVAL 1 MINUTE)");
        foreach (['panel' => 'OWN-MESSAGE-TEXT', 'login' => LOGIN_CODE_TEXT_PREFIX . '123456', 'alert' => 'LOW-CREDIT-TEXT'] as $channel => $text) {
            $insert->execute([$this->organizationId, $this->customerId, 'platmsg-' . $channel, $text, $channel]);
            $this->attempts[$channel] = (int)db()->lastInsertId();
        }
        db()->prepare("INSERT INTO outbound_message (sender_user_id, originator, destination, content, status, sent_at)
                       VALUES (?, '5000', '09121112233', ?, 'sent', UTC_TIMESTAMP())")->execute([$this->customerId, LOGIN_CODE_TEXT_PREFIX . '654321']);
        $this->legacyId = (int)db()->lastInsertId();
        $this->startServer(21000);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        db()->prepare('DELETE FROM ellsms_message_attempts WHERE user_id = ?')->execute([$this->customerId]);
        db()->prepare('DELETE FROM outbound_message WHERE id = ?')->execute([$this->legacyId]);
    }

    public function testOnlyTheAdminsSentReportListsThem(): void
    {
        $customer = $this->sessionFor($this->customerId, $this->organizationId);
        $admin = $this->sessionFor($this->adminId);

        $list = $this->request('GET', '/reports.php?_part=list', $customer)['body'];
        $this->assertStringContainsString('OWN-MESSAGE-TEXT', $list);
        $this->assertStringNotContainsString('LOW-CREDIT-TEXT', $list);
        $this->assertStringNotContainsString('کد ورود شما', $list, 'neither the gateway send nor the legacy one');

        $list = $this->request('GET', '/reports.php?_part=list&user_id=' . $this->customerId, $admin)['body'];
        foreach (['OWN-MESSAGE-TEXT', 'LOW-CREDIT-TEXT', '123456', '654321'] as $text) {
            $this->assertStringContainsString($text, $list);
        }

        foreach (['login', 'alert'] as $channel) {
            $detail = '/reports.php?_part=detail&m=D' . $this->attempts[$channel];
            $this->assertStringContainsString('پیام پیدا نشد', $this->request('GET', $detail, $customer)['body']);
            $body = $this->request('GET', $detail, $admin)['body'];
            $this->assertStringContainsString('در پنل مشتری نمایش داده نمی‌شود', $body);
            $this->assertStringNotContainsString('hidden_message_do', $body, 'nothing to remove');
        }
        $this->assertStringContainsString('hidden_message_do', $this->request('GET', '/reports.php?_part=detail&m=D' . $this->attempts['panel'], $admin)['body']);
    }

    public function testTheStatusReportCountsAndFiltersFollowTheViewer(): void
    {
        $customer = $this->sessionFor($this->customerId, $this->organizationId);
        $admin = $this->sessionFor($this->adminId);
        $total = static fn(string $html): string => preg_match('~<tr class="sr-total">.*?sr-c-total">([^<]*)<~s', $html, $m) === 1 ? $m[1] : 'none';

        $this->assertSame('۱', $total($this->request('GET', '/status-report.php?_part=report', $customer)['body']));
        $this->assertSame('۴', $total($this->request('GET', '/status-report.php?_part=report&user_id=' . $this->customerId, $admin)['body']));
        $this->assertSame('۲', $total($this->request('GET', '/status-report.php?_part=report&channel=login&user_id=' . $this->customerId, $admin)['body']));
        $this->assertSame('۱', $total($this->request('GET', '/status-report.php?_part=report&channel=login', $customer)['body']),
            'an admin-only channel is not a filter for a customer');

        $this->assertStringNotContainsString('value="login"', $this->request('GET', '/status-report.php', $customer)['body']);
        $this->assertStringContainsString('value="login"', $this->request('GET', '/status-report.php', $admin)['body']);
    }
}
