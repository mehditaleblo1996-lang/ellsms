<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HttpServer.php';
require_once dirname(__DIR__, 2) . '/app/Reports/SentMessages.php';
require_once dirname(__DIR__, 2) . '/app/Reports/CustomerMessageCounts.php';
require_once dirname(__DIR__, 2) . '/app/Reports/ExportJobs.php';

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

    /** «پیامک‌های سامانه»: what the system account sent and the codes and alerts sent before it existed. */
    public function testTheSystemTabHoldsNewAndOldCodesAndAlertsAndNothingElse(): void
    {
        $customer = $this->sessionFor($this->customerId, $this->organizationId);
        $admin = $this->sessionFor($this->adminId);
        db()->prepare('UPDATE user_ SET mobile = ? WHERE id = ?')->execute(['989121112233', $this->customerId]);
        $insert = db()->prepare("INSERT INTO ellsms_message_attempts
              (organization_id, user_id, reference_type, reference_id, status, destination, originator, content, send_channel, attempted_at)
            VALUES (NULL, 0, 'direct_send', ?, 'accepted', ?, '5000', ?, 'login', UTC_TIMESTAMP() - INTERVAL 1 MINUTE)");
        $token = bin2hex(random_bytes(4));
        $insert->execute(["platmsg-new-{$token}", '989121112233', LOGIN_CODE_TEXT_PREFIX . '777001']);
        $insert->execute(["platmsg-else-{$token}", '989129998877', LOGIN_CODE_TEXT_PREFIX . '777002']);

        try {
            $list = $this->request('GET', '/reports.php?_part=list&type=system', $admin)['body'];
            foreach (['777001', '777002', '123456', '654321', 'LOW-CREDIT-TEXT', 'notification', 'کد ورود به پنل', 'هشدار اعتبار کم'] as $text) {
                $this->assertStringContainsString($text, $list);
            }
            $this->assertStringNotContainsString('OWN-MESSAGE-TEXT', $list);

            $list = $this->request('GET', '/reports.php?_part=list&type=system&user_id=' . $this->customerId, $admin)['body'];
            foreach (['777001', '123456', '654321', 'LOW-CREDIT-TEXT'] as $text) {
                $this->assertStringContainsString($text, $list, 'one customer: old rows by account, new ones by mobile');
            }
            $this->assertStringNotContainsString('777002', $list);

            $list = $this->request('GET', '/reports.php?_part=list&type=direct&user_id=' . $this->customerId, $admin)['body'];
            $this->assertStringContainsString('OWN-MESSAGE-TEXT', $list);
            $this->assertStringNotContainsString('654321', $list, 'a system message is not in the «direct» tab too');

            $page = $this->request('GET', '/reports.php?type=system', $admin)['body'];
            $this->assertStringContainsString('پیامک‌های سامانه', $page);
            $this->assertStringContainsString('/admin/system-account', $page);

            $this->assertStringNotContainsString('پیامک‌های سامانه', $this->request('GET', '/reports.php?type=system', $customer)['body']);
            $this->assertStringNotContainsString('7770', $this->request('GET', '/reports.php?_part=list&type=system', $customer)['body']);

            $filters = report_export_filters_from_request(['id' => $this->adminId], ['type' => 'system', 'user_id' => $this->customerId], true);
            $this->assertSame(3, report_export_gateway_count(...report_export_gateway_filter_sql($filters)));
            $this->assertSame(1, backend_outbound_export_count(...report_export_filter_sql($filters)));
            $this->assertSame(0, report_export_bulk_count(...report_export_bulk_filter_sql($filters)));
            $this->assertFalse(report_export_filters_from_request(['id' => $this->customerId], ['type' => 'system'], false)['system_only']);
        } finally {
            db()->prepare('DELETE FROM ellsms_message_attempts WHERE user_id = 0 AND reference_id LIKE ?')->execute(["platmsg-%-{$token}"]);
        }
    }

    /** Under «notification» an admin sees whose code it was: as recorded, else by the recipient's mobile. */
    public function testAnAdminSeesWhoASystemMessageWasFor(): void
    {
        $admin = $this->sessionFor($this->adminId);
        $otherId = $this->commitUser('platfor_', false);
        $names = backend_usernames_by_ids([$this->customerId, $otherId]);
        $mobile = '98912' . random_int(1000000, 9999999);
        db()->prepare('UPDATE user_ SET mobile = ? WHERE id = ?')->execute(['0' . substr($mobile, 2), $this->customerId]);
        $token = bin2hex(random_bytes(4));
        $insert = db()->prepare("INSERT INTO ellsms_message_attempts
              (user_id, reference_type, reference_id, status, destination, originator, content, send_channel, attempted_at)
            VALUES (0, 'direct_send', ?, 'accepted', ?, '5000', ?, 'login', UTC_TIMESTAMP())");
        $ids = [];
        foreach (['old', 'recorded'] as $kind) {
            $insert->execute(["platfor-{$kind}-{$token}", $mobile, "FOR-{$kind}-{$token}"]);
            $ids[$kind] = (int)db()->lastInsertId();
        }
        system_message_users_record([$ids['recorded']], $otherId);
        try {
            $detail = fn(string $kind): string => $this->request('GET', '/reports.php?_part=detail&m=D' . $ids[$kind], $admin)['body'];
            $this->assertStringContainsString('/users.php?edit=' . $this->customerId . '">' . $names[$this->customerId], $detail('old'));
            $this->assertStringContainsString('/users.php?edit=' . $otherId . '">' . $names[$otherId], $detail('recorded'));
            $this->assertStringNotContainsString($names[$this->customerId], $detail('recorded'), 'the record wins over the number');

            $list = $this->request('GET', '/reports.php?_part=list&type=system', $admin)['body'];
            $this->assertStringContainsString('notification<br><span class="report-for">برای ' . $names[$otherId], $list);
            $this->assertStringContainsString('برای ' . $names[$this->customerId], $list);
            $this->assertStringContainsString('برای ' . $names[$otherId], $this->request('GET', '/index.php?_part=recent', $admin)['body']);

            $one = $this->request('GET', '/reports.php?_part=list&type=system&user_id=' . $otherId, $admin)['body'];
            $this->assertStringContainsString("FOR-recorded-{$token}", $one);
            $this->assertStringNotContainsString("FOR-old-{$token}", $one);
            $one = $this->request('GET', '/reports.php?_part=list&type=system&user_id=' . $this->customerId, $admin)['body'];
            $this->assertStringContainsString("FOR-old-{$token}", $one);
            $this->assertStringNotContainsString("FOR-recorded-{$token}", $one);
        } finally {
            db()->prepare('DELETE FROM ellsms_message_attempts WHERE reference_id LIKE ?')->execute(["platfor-%-{$token}"]);
            db()->prepare('DELETE FROM ellsms_system_message_users WHERE attempt_id = ?')->execute([$ids['recorded']]);
        }
    }

    /** user_id=notification picks the system account in every admin report, and never widens a customer's. */
    public function testTheSystemAccountCanBePickedAndCounted(): void
    {
        $customer = $this->sessionFor($this->customerId, $this->organizationId);
        $admin = $this->sessionFor($this->adminId);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $token = bin2hex(random_bytes(4));
        $sentCount = static fn(): int => array_column(customer_counts_sent($today, $today), 'interactive', 'user_id')[SYSTEM_ACCOUNT_ID] ?? 0;
        $operatorCount = static function () use ($today): int {
            $n = 0;
            foreach (operator_report_counts(operator_report_scope([], true, SYSTEM_ACCOUNT_FILTER), $today, $today, null, null, false) as $encodings) {
                $n += operator_report_derive(operator_report_statuses($encodings))['total_sent'];
            }
            return $n;
        };
        $before = [$sentCount(), $operatorCount()];
        db()->prepare("INSERT INTO ellsms_message_attempts
              (organization_id, user_id, reference_type, reference_id, status, destination, originator, content, send_channel, attempted_at)
            VALUES (NULL, 0, 'direct_send', ?, 'accepted', '989121112233', '5000', 'SYSTEM-OWN-TEXT', 'login', UTC_TIMESTAMP())")->execute(["platmsg-pick-{$token}"]);

        try {
            $list = $this->request('GET', '/reports.php?_part=list&user_id=notification', $admin)['body'];
            $this->assertStringContainsString('SYSTEM-OWN-TEXT', $list);
            $this->assertStringNotContainsString('OWN-MESSAGE-TEXT', $list);
            $this->assertStringContainsString('SYSTEM-OWN-TEXT', $this->request('GET', '/reports.php?_part=list&type=system&user_id=notification', $admin)['body']);
            $this->assertStringContainsString('OWN-MESSAGE-TEXT', $this->request('GET', '/reports.php?_part=list&user_id=0', $admin)['body'], '0 is still everyone');

            $list = $this->request('GET', '/reports.php?_part=list&user_id=notification', $customer)['body'];
            $this->assertStringContainsString('OWN-MESSAGE-TEXT', $list);
            $this->assertStringNotContainsString('SYSTEM-OWN-TEXT', $list);
            $this->assertStringNotContainsString('value="notification"', $this->request('GET', '/reports.php', $customer)['body']);

            foreach (['/reports.php', '/operator-reports.php', '/status-report.php'] as $page) {
                $this->assertStringContainsString('<option value="notification" selected>', $this->request('GET', $page . '?user_id=notification', $admin)['body'], $page);
            }
            $this->assertSame([$before[0] + 1, $before[1] + 1], [$sentCount(), $operatorCount()]);
            $counts = $this->request('GET', '/sent-count-report.php?_part=report', $admin)['body'];
            $this->assertStringContainsString('حساب سامانه', $counts);
            $this->assertStringContainsString('user_id=notification', $counts);

            $export = static fn(array $q): array => report_export_filters_from_request(['id' => 1], $q, true);
            [$where, $params] = report_export_gateway_filter_sql($export(['user_id' => 'notification']));
            $texts = array_column(report_export_gateway_page($where, $params, 1000), 'content');
            $this->assertContains('SYSTEM-OWN-TEXT', $texts);
            $this->assertNotContains('OWN-MESSAGE-TEXT', $texts);
            $this->assertSame(0, report_export_bulk_count(...report_export_bulk_filter_sql($export(['user_id' => 'notification']))));

            $users = $this->request('GET', '/users.php', $admin)['body'];
            $this->assertStringContainsString('<td>notification</td>', $users);
            $this->assertFalse(backend_create_account(['username' => 'Notification'])[0], 'the username is reserved');
        } finally {
            db()->prepare('DELETE FROM ellsms_message_attempts WHERE reference_id = ?')->execute(["platmsg-pick-{$token}"]);
        }
    }

    /** A send the gateway gave no clear answer to is in the cards, as it is in the list. */
    public function testAnUnknownOutcomeIsCountedInTheCards(): void
    {
        db()->prepare("UPDATE ellsms_message_attempts SET status = 'unknown', delivery_status = NULL WHERE id = ?")->execute([$this->attempts['panel']]);
        $f = sent_report_filters(['user_id' => $this->customerId], true, (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tehran')))->format('Y-m-d'));
        $summary = sent_report_summary($f, null, false, $parts);
        $this->assertSame(1, $summary['unknown']);
        $this->assertSame(sent_report_count($f, null, false), $summary['total']);

        $admin = $this->sessionFor($this->adminId);
        $this->assertStringContainsString('نامشخص', $this->request('GET', '/reports.php?_part=summary&user_id=' . $this->customerId, $admin)['body']);
        $list = $this->request('GET', '/reports.php?_part=list&status=unknown&user_id=' . $this->customerId, $admin)['body'];
        $this->assertStringContainsString('OWN-MESSAGE-TEXT', $list);
        $this->assertStringNotContainsString('LOW-CREDIT-TEXT', $list);
        $export = report_export_filters_from_request(['id' => 1], ['user_id' => $this->customerId, 'status' => 'unknown'], true);
        $this->assertSame(1, report_export_gateway_count(...report_export_gateway_filter_sql($export)));
        $this->assertSame(0, backend_outbound_export_count(...report_export_filter_sql($export)));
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
