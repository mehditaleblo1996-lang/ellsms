<?php

declare(strict_types=1);

namespace Tests\Integration;

/** Buying credit by number of SMS against real MySQL (app/CreditPurchase.php, docs/credit-purchase.md). */
final class CreditPurchaseTest extends IntegrationTestCase
{
    private string $mci;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['BILLING_TAX_PERCENT=10', 'PAYMENT_DEFAULT_GATEWAY=fake', 'ELLSMS_FAKE_PAYMENT_GATEWAY_ENABLED=1'] as $env) putenv($env);
        $this->mci = (string)db()->query("SELECT id FROM ellsms_sms_operators WHERE code = 'mci'")->fetchColumn();
    }

    protected function tearDown(): void
    {
        foreach (['BILLING_TAX_PERCENT', 'PAYMENT_DEFAULT_GATEWAY', 'ELLSMS_FAKE_PAYMENT_GATEWAY_ENABLED'] as $env) putenv($env);
        parent::tearDown();
    }

    private function price(?int $userId, string $column, string $encoding, int $millis): void
    {
        db()->prepare('INSERT INTO ellsms_gateway_prices (user_id, user_slot, gateway_id, gateway_slot, column_key, encoding, price_per_segment_millicredits, effective_from) VALUES (?, ?, NULL, 0, ?, ?, ?, ?)')
            ->execute([$userId, $userId ?? 0, $column, $encoding, $millis, gmdate('Y-m-d H:i:s', time() - 60)]);
    }

    public function testTheCustomersOwnPersianMciTariffIsUsed(): void
    {
        $customer = $this->makeUser();
        $other = $this->makeUser();
        $this->price(null, $this->mci, 'fa', 1_200_000);
        $this->price($customer, $this->mci, 'fa', 900_500);
        $this->price($customer, $this->mci, 'en', 2_000_000);
        $this->price($customer, 'other', 'fa', 3_000_000);

        self::assertSame(900_500, credit_purchase_tariff(['id' => $customer, 'organization_id' => null]));
        self::assertSame(1_200_000, credit_purchase_tariff(['id' => $other, 'organization_id' => null]));
    }

    public function testOnlinePurchaseInvoicesTheFormulaAndCreditsOnlyTheProduct(): void
    {
        $customer = $this->makeUser();
        $this->price($customer, $this->mci, 'fa', 1_150_500);
        $started = payment_start_online_credit_purchase(['id' => $customer, 'organization_id' => null], 10_000);
        self::assertTrue($started['ok'], $started['error'] ?? '');
        self::assertSame(11_505_000 + 1_150_500 + 400_000, $started['total']);

        $invoice = billing_invoice_with_payment($started['invoice_id'], null, $customer);
        self::assertSame(11_505_000, (int)$invoice['subtotal_amount']);
        self::assertSame(1_150_500, (int)$invoice['tax_amount']);
        self::assertSame(400_000, (int)$invoice['public_revenue_amount']);
        self::assertSame($started['total'], (int)$invoice['total_amount']);
        self::assertSame(10_000, (int)$invoice['items'][0]['quantity']);
        self::assertSame(1_150_500, (int)$invoice['items'][0]['unit_price_millicredits']);
        self::assertSame($started['total'] - 400_000, (int)$invoice['items'][0]['line_total']);

        $payment = $invoice['payment'];
        self::assertSame($started['total'], (int)$payment['amount_rial'], 'the gateway charges the invoice total');
        self::assertTrue(payment_claim_and_credit($payment, 'REF-1')['claimed']);
        self::assertSame(11_505_000, wallet_balance($customer)['available'], 'VAT and public revenue are never credited');
    }

    public function testAnAdminSetMinimumReplacesTheGeneralOneForThatUserOnly(): void
    {
        $admin = $this->makeUser(['is_admin' => 1]);
        $customer = $this->makeUser();
        $other = $this->makeUser();
        $this->price(null, $this->mci, 'fa', 1_000_000);

        self::assertTrue(credit_purchase_user_min_set($customer, 50_000, $admin));
        self::assertFalse(credit_purchase_user_min_set($customer, 50_000, $admin), 'nothing changed');
        $refused = credit_purchase_quote(['id' => $customer], 49_999);
        self::assertSame(['count_min', 50_000], [$refused['reason'], $refused['min_count']]);
        self::assertTrue(credit_purchase_quote(['id' => $customer], 50_000)['ok']);
        self::assertTrue(credit_purchase_quote(['id' => $other], 1_000)['ok'], 'other users keep the general minimum');
        manual_payment_methods_save(0, ['cash'], $admin);
        self::assertSame('count_min', manual_payment_submit(['id' => $customer, 'organization_id' => null], 'cash', 49_999, [], null)['reason']);
        self::assertSame([50_000, 100_000], credit_purchase_packages(50_000));

        self::assertFalse(credit_purchase_user_min_set($customer, 0, $admin));
        self::assertTrue(credit_purchase_user_min_set($customer, null, $admin));
        self::assertTrue(credit_purchase_quote(['id' => $customer], 1_000)['ok']);
    }

    public function testACountBelowTheMinimumCreatesNothing(): void
    {
        $customer = $this->makeUser();
        $this->price($customer, $this->mci, 'fa', 1_000_000);
        $min = credit_purchase_min_count(['id' => $customer], 1_000_000);
        self::assertSame('count_min', credit_purchase_quote(['id' => $customer], $min - 1)['reason']);
        self::assertSame('quote', payment_start_online_credit_purchase(['id' => $customer], $min - 1)['stage']);
        self::assertSame('count_max', credit_purchase_quote(['id' => $customer], CREDIT_PURCHASE_MAX_COUNT + 1)['reason']);
        self::assertSame(0, (int)db()->query('SELECT COUNT(*) FROM ellsms_payments WHERE user_id = ' . $customer)->fetchColumn());
    }
}
