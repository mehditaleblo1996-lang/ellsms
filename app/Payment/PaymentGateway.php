<?php
/**
 * ELLSMS — generic payment gateway abstraction.
 */

declare(strict_types=1);

require_once __DIR__ . '/../zarinpal.php';
require_once __DIR__ . '/FakeGateway.php';
require_once __DIR__ . '/SepGateway.php';

const PAYMENT_GATEWAYS = ['zarinpal', 'sep', 'fake'];

/**
 * Which adapter a NEW payment uses.
 *
 * Settings → «پرداخت» (ellsms_settings.payment_default_gateway) wins over PAYMENT_DEFAULT_GATEWAY.
 * The test suite reads the env only, so a developer database cannot change what the tests select.
 * `fake` is still refused unless ELLSMS_FAKE_PAYMENT_GATEWAY_ENABLED=1, from either source.
 */
function payment_gateway_configured(): string {
    $fromEnv = strtolower(trim((string)(env('PAYMENT_DEFAULT_GATEWAY', 'zarinpal') ?? 'zarinpal')));
    if ($fromEnv === '') {
        $fromEnv = 'zarinpal';
    }
    if (app_env() === 'testing') {
        return $fromEnv;
    }
    try {
        $chosen = strtolower(trim((string)(setting('payment_default_gateway', $fromEnv) ?? $fromEnv)));
        return $chosen !== '' ? $chosen : 'zarinpal';
    } catch (Throwable) {
        return $fromEnv;
    }
}

function payment_gateway_name(): string {
    $configured = payment_gateway_configured();
    if ($configured === 'fake' && !payment_fake_gateway_enabled()) {
        return 'zarinpal';
    }
    return in_array($configured, PAYMENT_GATEWAYS, true) ? $configured : 'zarinpal';
}

/**
 * The gateway amount must always equal the accounting invoice total.
 *
 * - Retry flow: the invoice already exists, so its immutable total is authoritative.
 * - Initial flow where the invoice is issued before gateway creation (credit purchase): same.
 * - Subscription flow currently creates the gateway request before issuing its invoice; in that
 *   narrow case derive the same VAT formula from the server-side base amount, persist it on the
 *   payment row, and billing_invoice_create() will produce the identical total a few lines later.
 *
 * This keeps provider verification, payment.amount_rial and invoice.total_amount identical and
 * prevents a 10% VAT invoice from accidentally charging only the pre-tax amount.
 */
function payment_gateway_effective_amount(int $paymentId, int $baseAmountRial): int {
    $st = db()->prepare('SELECT total_amount FROM ellsms_invoices WHERE payment_id=? LIMIT 1');
    $st->execute([$paymentId]);
    $invoiceTotal = $st->fetchColumn();
    if ($invoiceTotal !== false && (int)$invoiceTotal > 0) {
        $amount = (int)$invoiceTotal;
    } else {
        $taxPercent = function_exists('billing_tax_percent') ? billing_tax_percent() : 10;
        $tax = function_exists('billing_calculate_tax')
            ? billing_calculate_tax($baseAmountRial, $taxPercent)
            : intdiv(max(0, $baseAmountRial) * max(0, $taxPercent), 100);
        $amount = max(0, $baseAmountRial) + $tax;
    }

    db()->prepare('UPDATE ellsms_payments SET amount_rial=? WHERE id=? AND amount_rial<>?')
        ->execute([$amount, $paymentId, $amount]);
    return $amount;
}

function payment_gateway_create(string $gateway, int $amountRial, int $paymentId, string $description, string $mobile = ''): array {
    $amountRial = payment_gateway_effective_amount($paymentId, $amountRial);
    return match ($gateway) {
        'fake' => payment_fake_gateway_create($amountRial, $paymentId, $description, $mobile),
        'sep' => payment_sep_gateway_create($amountRial, $paymentId, $description, $mobile),
        default => payment_zarinpal_gateway_create($amountRial, $paymentId, $description, $mobile),
    };
}

function payment_gateway_redirect_url(string $gateway, string $authority): string {
    return match ($gateway) {
        'fake' => payment_fake_gateway_redirect_url($authority),
        'sep' => payment_sep_redirect_url($authority),
        default => zarinpal_start_pay_url($authority),
    };
}

function payment_gateway_verify(string $gateway, int $amountRial, string $authority): array {
    return match ($gateway) {
        'fake' => payment_fake_gateway_verify($amountRial, $authority),
        'sep' => payment_sep_gateway_verify($amountRial, $authority),
        default => payment_zarinpal_gateway_verify($amountRial, $authority),
    };
}

function payment_gateway_label(string $gateway): string {
    return match ($gateway) {
        'sep' => 'پرداخت الکترونیک سامان',
        'zarinpal' => 'زرین‌پال',
        'fake' => 'پرداخت آزمایشی',
        default => $gateway,
    };
}

function payment_gateway_supports_refund(string $gateway): bool {
    return match ($gateway) {
        'fake' => true,
        default => false,
    };
}

function payment_zarinpal_gateway_create(int $amountRial, int $paymentId, string $description, string $mobile): array {
    [$ok, $message, $authority] = zarinpal_request($amountRial, $paymentId, $description, $mobile);
    return ['ok' => $ok, 'message' => $message, 'authority' => $authority];
}

function payment_zarinpal_gateway_verify(int $amountRial, string $authority): array {
    [$ok, $message, $refId] = zarinpal_verify($amountRial, $authority);
    return ['ok' => $ok, 'message' => $message, 'ref_id' => $refId, 'verified_amount_rial' => null];
}

/**
 * Starts an online credit purchase of $count SMS (public/buy-credit.php and the Android app's
 * POST /purchase): prices it (app/CreditPurchase.php), then the payment row, its invoice and the gateway
 * request for that exact total. The wallet is later credited count × tariff, without VAT and revenue.
 *
 * @return array{ok:bool, stage?:string, error?:string, payment_id?:int, invoice_id?:int, total?:int, redirect?:string}
 */
function payment_start_online_credit_purchase(array $me, int $count): array {
    $quote = credit_purchase_quote($me, $count);
    if (!$quote['ok']) return ['ok' => false, 'stage' => 'quote', 'error' => credit_purchase_error_message($quote)];
    $credits = $quote['credits'];
    $gateway = payment_gateway_name();
    db()->prepare('INSERT INTO ellsms_payments (user_id, organization_id, credits, amount_rial, gateway) VALUES (?,?,?,?,?)')
       ->execute([$me['id'], $me['organization_id'] ?? null, $credits, $quote['total'], $gateway]);
    $paymentId = (int)db()->lastInsertId();

    // Issue the invoice before contacting the provider; payment_gateway_create() then charges this
    // exact immutable total.
    $organizationId = isset($me['organization_id']) ? (int)$me['organization_id'] : null;
    $invoiceResult = credit_purchase_invoice($paymentId, $organizationId, (int)$me['id'], $quote);
    if (!$invoiceResult['ok']) {
        db()->prepare("UPDATE ellsms_payments SET status='failed' WHERE id=?")->execute([$paymentId]);
        return ['ok' => false, 'stage' => 'invoice', 'error' => 'صدور فاکتور ممکن نشد. پرداخت شروع نشد.', 'payment_id' => $paymentId];
    }
    $totalAmountRial = (int)$invoiceResult['total_amount'];
    audit((int)$me['id'], 'invoice.issued_for_credit_purchase', "payment=#{$paymentId} count={$count} credit={$credits}rial total={$totalAmountRial}rial");

    $description = 'خرید ' . number_format($count) . ' پیامک اعتبار داتیس رایان گستر ایرانیان';
    $create = payment_gateway_create($gateway, $totalAmountRial, $paymentId, $description, (string)($me['mobile'] ?? ''));
    if (!$create['ok']) {
        db()->prepare("UPDATE ellsms_payments SET status='failed' WHERE id=?")->execute([$paymentId]);
        audit((int)$me['id'], 'payment.gateway_init_failed', "payment=#{$paymentId} gateway={$gateway}");
        return ['ok' => false, 'stage' => 'gateway', 'payment_id' => $paymentId,
            'error' => 'شروع پرداخت ممکن نشد. فاکتور پرداخت‌نشده ثبت شد و می‌توانید از بخش فاکتورها دوباره پرداخت را انجام دهید.'];
    }
    db()->prepare('UPDATE ellsms_payments SET authority=? WHERE id=?')->execute([$create['authority'], $paymentId]);
    audit((int)$me['id'], 'payment.request', "#{$paymentId} credit={$credits}rial paid={$totalAmountRial}rial gateway={$gateway}");
    return ['ok' => true, 'payment_id' => $paymentId, 'invoice_id' => (int)($invoiceResult['invoice_id'] ?? 0), 'total' => $totalAmountRial,
        'redirect' => payment_gateway_redirect_url($gateway, (string)$create['authority'])];
}
