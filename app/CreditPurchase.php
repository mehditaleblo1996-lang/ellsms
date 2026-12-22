<?php
/**
 * ELLSMS — buying credit by number of SMS (docs/credit-purchase.md).
 *
 * The customer asks for a number of messages; the amounts follow from its own tariff:
 *
 *   base    = count × the customer's Hamrah-e Aval (MCI) price per segment  -> credited to the wallet
 *   VAT     = BILLING_TAX_PERCENT (10%) of base
 *   revenue = count × 40 Rial («درآمد عمومی دولت»)
 *   payable = base + VAT + revenue
 *
 * credit_purchase_quote() is the only place these are put together: the web page, the manual payment
 * methods, the Android app and the invoice all use it. No amount is ever taken from a request.
 */

declare(strict_types=1);

/** «درآمد عمومی دولت», Rial per SMS bought. */
const CREDIT_PURCHASE_PUBLIC_REVENUE_RIAL = 40;

/** Upper bound of one purchase, far above any real one; keeps every product inside its column. */
const CREDIT_PURCHASE_MAX_COUNT = 100_000_000;

const CREDIT_PURCHASE_DEFAULT_PACKAGES = '1000,5000,10000,50000,100000';

/** Whether 2026_12_28_invoice_sms_count.sql has been applied. Cached per process. */
function credit_purchase_available(): bool {
    static $available = false;
    if (!$available) {
        try {
            db()->query('SELECT public_revenue_amount FROM ellsms_invoices LIMIT 0');
            $available = true;
        } catch (PDOException) {
        }
    }
    return $available;
}

/** Pure: the amounts of $count messages at $unitMillicredits (thousandths of a Rial) each. */
function credit_purchase_amounts(int $count, int $unitMillicredits, int $taxPercent): array {
    $base = sms_pricing_cost_for_segments($count, $unitMillicredits);
    $tax = billing_calculate_tax($base, $taxPercent);
    $revenue = max(0, $count) * CREDIT_PURCHASE_PUBLIC_REVENUE_RIAL;
    return ['credits' => $base, 'tax' => $tax, 'public_revenue' => $revenue, 'total' => $base + $tax + $revenue];
}

/** Pure: the fewest messages whose base amount reaches $rial. */
function credit_purchase_count_for_rial(int $rial, int $unitMillicredits): int {
    if ($rial <= 0 || $unitMillicredits <= 0) return 0;
    return intdiv($rial * SMS_PRICE_SCALE + $unitMillicredits - 1, $unitMillicredits);
}

/**
 * What $user pays for one Persian segment to Hamrah-e Aval, in thousandths of a Rial: the same figure
 * «تعرفه من» shows. When its lines are priced differently, the dearest one, so the credit covers the
 * requested number from any of them. Null when no price is configured.
 */
function credit_purchase_tariff(array $user): ?int {
    $mci = null;
    foreach (gateway_price_matrix_columns() as $column) {
        if (operator_logo_key((string)($column['code'] ?? '')) === 'mci') { $mci = $column['key']; break; }
    }
    if ($mci === null) return null;
    $key = reseller_tariff_cell_key($mci, 'fa');
    $prices = [];
    foreach (customer_tariff_rows($user) as $row) {
        if (($row['prices'][$key] ?? 0) > 0) $prices[] = (int)$row['prices'][$key];
    }
    return $prices === [] ? null : max($prices);
}

/** Whether 2026_12_29_user_min_purchase_count.sql has been applied. */
function credit_purchase_user_min_available(): bool {
    static $available = false;
    if (!$available) {
        try {
            db()->query('SELECT min_purchase_count FROM ellsms_meta LIMIT 0');
            $available = true;
        } catch (PDOException) {
        }
    }
    return $available;
}

/** The minimum number of SMS a platform admin set for $userId, or null for the general rule. */
function credit_purchase_user_min(int $userId): ?int {
    if (!credit_purchase_user_min_available()) return null;
    $st = db()->prepare('SELECT min_purchase_count FROM ellsms_meta WHERE user_id = ?');
    $st->execute([$userId]);
    $min = (int)$st->fetchColumn();
    return $min > 0 ? $min : null;
}

/**
 * Sets the minimum number of SMS $userId may buy at a time; null returns it to the general rule.
 * Audited; a no-op when nothing changes.
 *
 * @return bool whether the value changed
 */
function credit_purchase_user_min_set(int $userId, ?int $count, int $byUserId): bool {
    if (!credit_purchase_user_min_available() || $userId <= 0) return false;
    if ($count !== null && ($count < 1 || $count > CREDIT_PURCHASE_MAX_COUNT)) return false;
    $st = db()->prepare('UPDATE ellsms_meta SET min_purchase_count = ? WHERE user_id = ? AND NOT (min_purchase_count <=> ?)');
    $st->execute([$count, $userId, $count]);
    if ($st->rowCount() === 0) return false;
    audit($byUserId, 'user.min_purchase_count', "user_id={$userId} count=" . ($count ?? 'default'));
    return true;
}

/**
 * The fewest messages one purchase of $user may ask for: the user's own minimum when an admin set one,
 * else `min_credit_purchase` (Rial, before VAT) at this tariff.
 */
function credit_purchase_min_count(array $user, int $unitMillicredits): int {
    $own = credit_purchase_user_min((int)$user['id']);
    if ($own !== null) return $own;
    return max(1, credit_purchase_count_for_rial((int)setting('min_credit_purchase', '100000'), $unitMillicredits));
}

/** Suggested numbers of messages (`sms_count_packages`), without those below the minimum. @return list<int> */
function credit_purchase_packages(int $minCount): array {
    $counts = array_map('intval', explode(',', from_persian_digits((string)setting('sms_count_packages', CREDIT_PURCHASE_DEFAULT_PACKAGES))));
    return array_values(array_unique(array_filter($counts, static fn(int $n): bool => $n >= $minCount && $n <= CREDIT_PURCHASE_MAX_COUNT)));
}

/**
 * Prices a purchase of $count messages for $user.
 *
 * @return array{ok:bool, reason?:string, min_count?:int, count?:int, unit_millicredits?:int, credits?:int, tax?:int, public_revenue?:int, total?:int}
 */
function credit_purchase_quote(array $user, int $count): array {
    if (!credit_purchase_available()) return ['ok' => false, 'reason' => 'purchase_not_ready'];
    $unit = credit_purchase_tariff($user);
    if ($unit === null) return ['ok' => false, 'reason' => 'no_tariff'];
    $min = credit_purchase_min_count($user, $unit);
    if ($count < $min) return ['ok' => false, 'reason' => 'count_min', 'min_count' => $min];
    if ($count > CREDIT_PURCHASE_MAX_COUNT) return ['ok' => false, 'reason' => 'count_max'];
    return ['ok' => true, 'count' => $count, 'unit_millicredits' => $unit]
        + credit_purchase_amounts($count, $unit, billing_tax_percent());
}

function credit_purchase_error_message(array $quote): string {
    return match ($quote['reason'] ?? '') {
        'no_tariff' => 'تعرفه‌ی همراه اول برای حساب شما تعریف نشده است. با پشتیبانی تماس بگیرید.',
        'count_min' => 'حداقل تعداد خرید ' . to_persian_digits(number_format((int)$quote['min_count'])) . ' پیامک است.',
        'count_max' => 'حداکثر تعداد هر خرید ' . to_persian_digits(number_format(CREDIT_PURCHASE_MAX_COUNT)) . ' پیامک است.',
        default     => 'خرید اعتبار موقتاً در دسترس نیست. چند دقیقه‌ی دیگر دوباره تلاش کنید.',
    };
}

/** Issues the invoice of $quote for a payment row that already exists. */
function credit_purchase_invoice(int $paymentId, ?int $organizationId, int $userId, array $quote, string $note = ''): array {
    return billing_invoice_create($paymentId, $organizationId, $userId, 'credit', [[
        'item_type' => 'sms_credit', 'reference_code' => null,
        'description' => 'خرید ' . number_format($quote['count']) . ' پیامک (تعرفه همراه اول)' . $note,
        'quantity' => $quote['count'],
        'unit_price' => intdiv($quote['unit_millicredits'], SMS_PRICE_SCALE),
        'unit_price_millicredits' => $quote['unit_millicredits'],
    ]], null, null, $quote['public_revenue']);
}

/** Rial figure of a thousandths-of-a-Rial price, without trailing zeros: 1250500 -> «1,250.5». */
function credit_purchase_format_unit(int $millicredits): string {
    return rtrim(rtrim(number_format($millicredits / SMS_PRICE_SCALE, 3, '.', ','), '0'), '.');
}
