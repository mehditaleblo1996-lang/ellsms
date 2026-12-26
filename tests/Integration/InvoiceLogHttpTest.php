<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HttpServer.php';

/**
 * «مشاهده فاکتور» and «لاگ فاکتور»: an admin opens any customer's invoice from the finance page and sees
 * who issued, viewed and changed it; a customer opens only its own and never sees the log.
 */
final class InvoiceLogHttpTest extends TestCase
{
    use HttpServer;

    private int $adminId = 0;
    private int $customerId = 0;
    private int $strangerId = 0;
    private int $organizationId = 0;
    private int $strangerOrganizationId = 0;
    private int $invoiceId = 0;

    protected function setUp(): void
    {
        IntegrationTestCase::skipUnlessTestDatabaseConfigured($this);
        IntegrationTestCase::ensureSchemaLoaded();
        $this->adminId = $this->commitUser('invlog_', true);
        $this->customerId = $this->commitUser('invlog_', false);
        $this->strangerId = $this->commitUser('invlog_', false);
        $this->organizationId = (int)create_organization($this->customerId, 'Invoice Log Org')['organization_id'];
        $this->strangerOrganizationId = (int)create_organization($this->strangerId, 'Invoice Log Stranger')['organization_id'];
        db()->prepare("INSERT INTO ellsms_payments (user_id, organization_id, credits, purpose, amount_rial) VALUES (?,?, 1000, 'credit', 1000)")
            ->execute([$this->customerId, $this->organizationId]);
        $result = billing_invoice_create((int)db()->lastInsertId(), $this->organizationId, $this->customerId, 'credit',
            [['item_type' => 'sms_credit', 'reference_code' => null, 'description' => 'خرید اعتبار', 'quantity' => 1, 'unit_price' => 1000]]);
        $this->invoiceId = (int)$result['invoice_id'];
        $this->startServer(21100);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        db()->prepare('DELETE FROM ellsms_invoice_events WHERE invoice_id = ?')->execute([$this->invoiceId]);
    }

    /** @return list<array{0:string, 1:?int, 2:string}> newest first */
    private function log(): array
    {
        return array_map(static fn(array $e): array => [$e['event'], $e['user_id'], $e['ip']], invoice_events($this->invoiceId));
    }

    public function testAnAdminOpensACustomersInvoiceFromTheFinancePageAndSeesItsLog(): void
    {
        $admin = $this->sessionFor($this->adminId);
        $url = '/invoices.php?id=' . $this->invoiceId;

        $finance = $this->request('GET', '/financial-admin.php?tab=invoices', $admin);
        $this->assertSame(200, $finance['code']);
        $this->assertStringContainsString('href="' . $url . '">مشاهده فاکتور</a>', $finance['body']);

        $customer = $this->sessionFor($this->customerId, $this->organizationId);
        for ($i = 0; $i < 2; $i++) {
            $page = $this->request('GET', $url, $customer);
            $this->assertSame(200, $page['code']);
            $this->assertStringNotContainsString('لاگ فاکتور', $page['body'], 'the log is for admins');
        }
        $this->assertSame([['viewed', $this->customerId, '127.0.0.1'], ['issued', $this->customerId, '']], $this->log(), 'a reload is the same view');

        $page = $this->request('GET', $url, $admin);
        $this->assertSame(200, $page['code']);
        $this->assertStringContainsString('لاگ فاکتور', $page['body']);
        foreach (['صدور فاکتور', 'مشاهده فاکتور', '127.0.0.1', backend_usernames_by_ids([$this->customerId])[$this->customerId]] as $text) {
            $this->assertStringContainsString($text, $page['body']);
        }
        $this->assertStringNotContainsString('پرداخت این فاکتور', $page['body'], 'an admin does not pay for the customer');
        $this->assertStringContainsString('href="/financial-admin.php?tab=invoices">بازگشت', $page['body']);
    }

    public function testAnotherCustomerCannotOpenItAndNothingIsLogged(): void
    {
        $stranger = $this->sessionFor($this->strangerId, $this->strangerOrganizationId);
        $this->assertSame(302, $this->request('GET', '/invoices.php?id=' . $this->invoiceId, $stranger)['code']);
        $this->assertSame([['issued', $this->customerId, '']], $this->log());
        $this->assertStringNotContainsString('مشاهده فاکتور</a>', $this->request('GET', '/financial-admin.php?tab=invoices', $stranger)['body']);
    }

    public function testAStateChangeIsLoggedOnceWithItsReason(): void
    {
        $this->assertTrue(billing_invoice_cancel($this->invoiceId, 'اشتباه صادر شد'));
        billing_invoice_cancel($this->invoiceId, 'دوباره');
        $events = invoice_events($this->invoiceId);
        $this->assertSame(['cancelled', 'issued'], array_column($events, 'event'));
        $this->assertSame('اشتباه صادر شد', $events[0]['note']);
        $this->assertNull($events[0]['user_id'], 'nobody is signed in here: the system');
    }

    public function testTheMigrationFillsTheLogOfOlderInvoicesOnce(): void
    {
        $db = db();
        $db->prepare('DELETE FROM ellsms_invoice_events WHERE invoice_id = ?')->execute([$this->invoiceId]);
        $db->prepare("UPDATE ellsms_invoices SET paid_at = '2026-01-02 03:04:05' WHERE id = ?")->execute([$this->invoiceId]);
        $number = (string)billing_invoice_by_id($this->invoiceId, $this->organizationId, $this->customerId)['invoice_number'];
        $db->prepare('INSERT INTO ellsms_audit_log (user_id, action, details, ip) VALUES (?,?,?,?)')
           ->execute([$this->adminId, 'invoice.admin_marked_paid', "invoice={$number} note=واریز کارت", '10.0.0.7']);
        $run = new \ReflectionMethod(IntegrationTestCase::class, 'runSqlFile');
        for ($i = 0; $i < 2; $i++) {
            $run->invoke(null, $db, dirname(__DIR__, 2) . '/db/migrations/2027_01_02_invoice_events.sql');
        }
        $events = array_column(invoice_events($this->invoiceId), null, 'event');
        $this->assertCount(3, invoice_events($this->invoiceId), 'a second run adds nothing');
        $this->assertEqualsCanonicalizing(['issued', 'paid', 'marked_paid'], array_keys($events));
        $this->assertSame(['10.0.0.7', 'واریز کارت', $this->adminId], [$events['marked_paid']['ip'], $events['marked_paid']['note'], $events['marked_paid']['user_id']]);
        $this->assertSame('2026-01-02 03:04:05', $events['paid']['created_at']);
    }
}
