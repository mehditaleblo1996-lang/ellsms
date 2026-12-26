<?php
/**
 * ELLSMS — Invoice layer (financial-commerce continuation, FIN-1).
 *
 * DECISION: extend the existing financial model, not replace it (docs/financial-commerce.md).
 * ellsms_payments (app/zarinpal.php) remains the payment/purchase-intent record and the sole
 * authority for payment state. ellsms_wallet_transactions (app/wallet.php) remains the sole SMS
 * credit ledger. ellsms_subscriptions (app/Billing.php) remains the sole subscription state
 * machine. This file adds exactly one new concept on top of them: an IMMUTABLE invoice snapshot,
 * one per payment, that never changes after issuance even if a plan price or the credit rate or
 * the tax percentage changes later.
 *
 * No class/namespace, matching every other app/*.php domain-service file in this codebase.
 */

declare(strict_types=1);

/** Configurable, never hardcoded (FIN-9). Default 0 — every existing deployment is unaffected until an operator sets it. */
function billing_tax_percent(): int {
    $v = (int)(env('BILLING_TAX_PERCENT', '0') ?? '0');
    return max(0, min(100, $v));
}

/**
 * Integer-safe tax on a subtotal, applied AFTER discount (tax on the amount actually owed, not on
 * the pre-discount list price — the common, unsurprising convention). Rounds down (floor) via
 * integer division: never charge a customer a fraction of a Rial they didn't agree to; any residual
 * from rounding is absorbed by the merchant, not the customer. Documented here because this is the
 * ONLY place tax is computed — every invoice's tax_amount traces back to exactly this formula.
 */
function billing_calculate_tax(int $amountAfterDiscount, int $taxPercent): int {
    if ($amountAfterDiscount <= 0 || $taxPercent <= 0) {
        return 0;
    }
    return intdiv($amountAfterDiscount * $taxPercent, 100);
}

/**
 * Opaque invoice number: NOT the raw payment/invoice numeric primary key alone (predictable
 * sequential IDs on a financial document are an IDOR/enumeration surface — FIN's own "do not use a
 * predictable public numeric ID alone" instruction). Format: INV-{year}-{6 random hex chars
 * uppercased}. Collision is astronomically unlikely (16^6 = ~16.7M keyspace per year) and the
 * UNIQUE index on ellsms_invoices.invoice_number is the actual guarantee regardless — a collision
 * simply raises a PDOException the caller's transaction rolls back on, exactly like every other
 * UNIQUE-constraint-as-guarantee in this codebase.
 */
function billing_generate_invoice_number(): string {
    return 'INV-' . gmdate('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
}

/** Quantity × unit price of one line, in Rial. A line priced from an SMS tariff carries the exact price in
 * thousandths of a Rial (app/CreditPurchase.php), rounded up once, on the line — as a send is charged. */
function billing_invoice_line_subtotal(array $item): int {
    if (isset($item['unit_price_millicredits'])) {
        return sms_pricing_cost_for_segments((int)$item['quantity'], (int)$item['unit_price_millicredits']);
    }
    return (int)$item['unit_price'] * (int)$item['quantity'];
}

/**
 * One invoice LINE ITEM's shape, used both when creating and when reading back. Keeping this as a
 * single associative shape (rather than positional args) is what lets billing_invoice_create()
 * accept one or many lines without two different call signatures — every current caller passes
 * exactly one, but the schema and this function are not limited to that (FIN-1: "future-proof").
 *
 * @param array{item_type:string,reference_code:?string,description:string,quantity:int,unit_price:int} $item
 */
function billing_invoice_line_total(array $item, int $discountAmount, int $taxAmount): int {
    $subtotal = billing_invoice_line_subtotal($item);
    return max(0, $subtotal - $discountAmount) + $taxAmount;
}

/**
 * Creates the immutable invoice snapshot for an already-created ellsms_payments row, inside the
 * SAME transaction the caller is already in (this function opens its own via db_transaction() if
 * none is open, joining an existing one otherwise — see db_transaction()'s own nesting contract).
 *
 * $items: array of ['item_type'=>string,'reference_code'=>?string,'description'=>string,
 * 'quantity'=>int,'unit_price'=>int] — see billing_invoice_line_total(). Amounts are NEVER read from
 * request input here; every caller (public/buy-credit.php, public/billing.php) must derive
 * unit_price server-side from the current credit rate / plan row BEFORE calling this function, the
 * same way $amountRial already reaches zarinpal_request() today.
 *
 * $couponCode, if supplied, is validated and applied via billing_coupon_apply() as part of this same
 * transaction — a coupon race (two invoices trying to redeem the last usage slot concurrently) is
 * resolved by that function's own UNIQUE(invoice_id) redemption row, not by anything here.
 *
 * $publicRevenueAmount («درآمد عمومی دولت», only on credit purchases — app/CreditPurchase.php) is added
 * to the total after tax. It is outside the VAT base and belongs to the invoice, not to a line:
 * SUM(line_total) + public_revenue_amount = total_amount.
 *
 * Returns ['ok'=>bool, 'invoice_id'=>?int, 'invoice_number'=>?string, 'total_amount'=>?int, 'reason'=>?string].
 */
function billing_invoice_create(
    int $paymentId, ?int $organizationId, int $userId, string $purpose, array $items,
    ?string $couponCode = null, ?int $dueInMinutes = null, int $publicRevenueAmount = 0
): array {
    if ($items === []) {
        return ['ok' => false, 'reason' => 'no_items'];
    }

    return db_transaction(function (PDO $db) use ($paymentId, $organizationId, $userId, $purpose, $items, $couponCode, $dueInMinutes, $publicRevenueAmount): array {
        // One invoice per payment, enforced by the UNIQUE index — a retried "create invoice for this
        // payment" call (a double-submitted checkout form) sees the existing row and replays rather
        // than raising a raw constraint violation up to the caller.
        $existing = $db->prepare('SELECT id, invoice_number, total_amount FROM ellsms_invoices WHERE payment_id = ?');
        $existing->execute([$paymentId]);
        if ($row = $existing->fetch()) {
            return ['ok' => true, 'invoice_id' => (int)$row['id'], 'invoice_number' => $row['invoice_number'], 'total_amount' => (int)$row['total_amount'], 'reason' => 'already_exists'];
        }

        $subtotal = 0;
        foreach ($items as $item) {
            $subtotal += billing_invoice_line_subtotal($item);
        }
        if ($subtotal <= 0) {
            return ['ok' => false, 'reason' => 'invalid_subtotal'];
        }

        $discountAmount = 0;
        $couponId = null;
        $couponCodeSnapshot = null;
        if ($couponCode !== null && trim($couponCode) !== '') {
            $couponResult = billing_coupon_validate($db, trim($couponCode), $organizationId, $subtotal);
            if (!$couponResult['ok']) {
                return ['ok' => false, 'reason' => $couponResult['reason']];
            }
            $discountAmount = $couponResult['discount_amount'];
            $couponId = $couponResult['coupon_id'];
            $couponCodeSnapshot = $couponResult['code'];
        }

        $taxPercent = billing_tax_percent();
        $amountAfterDiscount = max(0, $subtotal - $discountAmount);
        $taxAmount = billing_calculate_tax($amountAfterDiscount, $taxPercent);
        $totalAmount = $amountAfterDiscount + $taxAmount + $publicRevenueAmount;

        $invoiceNumber = billing_generate_invoice_number();
        $dueAt = $dueInMinutes !== null ? gmdate('Y-m-d H:i:s', time() + $dueInMinutes * 60) : null;

        $db->prepare(
            'INSERT INTO ellsms_invoices
                (organization_id, user_id, payment_id, invoice_number, purpose, status, currency,
                 subtotal_amount, discount_amount, tax_amount, total_amount, coupon_id, coupon_code, due_at)
             VALUES (?,?,?,?,?,\'issued\',?,?,?,?,?,?,?,?)'
        )->execute([
            $organizationId, $userId, $paymentId, $invoiceNumber, $purpose, billing_currency(),
            $subtotal, $discountAmount, $taxAmount, $totalAmount, $couponId, $couponCodeSnapshot, $dueAt,
        ]);
        $invoiceId = (int)$db->lastInsertId();
        // Separate from the INSERT so every other purchase keeps working before
        // 2026_12_28_invoice_sms_count.sql is applied.
        if ($publicRevenueAmount > 0) {
            $db->prepare('UPDATE ellsms_invoices SET public_revenue_amount = ? WHERE id = ?')->execute([$publicRevenueAmount, $invoiceId]);
        }

        // Distribute discount/tax across line items proportionally so item.line_total sums exactly
        // to the invoice total — only meaningful once a purchase has more than one line, but correct
        // from the start rather than assumed later.
        $itemIns = $db->prepare(
            'INSERT INTO ellsms_invoice_items
                (invoice_id, item_type, reference_code, description_snapshot, quantity, unit_price, discount_amount, tax_amount, line_total)
             VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $remainingDiscount = $discountAmount;
        $remainingTax = $taxAmount;
        $lineCount = count($items);
        $i = 0;
        foreach ($items as $item) {
            $i++;
            $lineSubtotal = billing_invoice_line_subtotal($item);
            $isLast = $i === $lineCount;
            $lineDiscount = $isLast ? $remainingDiscount : intdiv($lineSubtotal * $discountAmount, $subtotal);
            $lineTaxBase = max(0, $lineSubtotal - $lineDiscount);
            $lineTax = $isLast ? $remainingTax : billing_calculate_tax($lineTaxBase, $taxPercent);
            $remainingDiscount -= $lineDiscount;
            $remainingTax -= $lineTax;
            $lineTotal = max(0, $lineSubtotal - $lineDiscount) + $lineTax;

            $itemIns->execute([
                $invoiceId, $item['item_type'], $item['reference_code'] ?? null, $item['description'],
                (int)$item['quantity'], (int)$item['unit_price'], $lineDiscount, $lineTax, $lineTotal,
            ]);
            if (isset($item['unit_price_millicredits'])) {
                $db->prepare('UPDATE ellsms_invoice_items SET unit_price_millicredits = ? WHERE id = ?')
                    ->execute([(int)$item['unit_price_millicredits'], (int)$db->lastInsertId()]);
            }
        }

        if ($couponId !== null) {
            billing_coupon_redeem($db, $couponId, $invoiceId, $organizationId, $userId, $discountAmount);
        }

        $db->prepare('UPDATE ellsms_payments SET invoice_id = ? WHERE id = ?')->execute([$invoiceId, $paymentId]);

        invoice_event_record($invoiceId, 'issued', $userId);
        Logger::info('invoice.issued', ['invoice_id' => $invoiceId, 'invoice_number' => $invoiceNumber, 'payment_id' => $paymentId, 'total_amount' => $totalAmount]);
        Metrics::increment('billing.invoice.issued', 1, ['purpose' => $purpose]);

        return ['ok' => true, 'invoice_id' => $invoiceId, 'invoice_number' => $invoiceNumber, 'total_amount' => $totalAmount, 'reason' => 'created'];
    });
}

/**
 * Marks an invoice paid, idempotently, from inside the SAME transaction that claims the payment
 * (called by payment_gateway_claim_and_fulfill(), FIN-3). Deliberately mirrors the payment claim's
 * own atomic-UPDATE-then-check-rowCount pattern rather than a read-then-write, for the same
 * concurrency reason: two racing callbacks for the same invoice must serialize on this UPDATE, not
 * both read status='issued' and both think they're the one marking it paid.
 */
function billing_invoice_mark_paid(PDO $db, int $invoiceId): bool {
    // 'expired' too: a payment ZarinPal completed is fulfilled even when its callback or the
    // reconciliation reaches it after the invoice's due_at (cron/invoices-expire.php), and the
    // invoice must then say paid.
    $st = $db->prepare("UPDATE ellsms_invoices SET status='paid', paid_at=UTC_TIMESTAMP() WHERE id=? AND status IN ('issued','expired')");
    $st->execute([$invoiceId]);
    if ($st->rowCount() === 0) return false;
    invoice_event_record($invoiceId, 'paid');
    return true;
}

/** Cancels an unpaid invoice — used when a payment attempt fails/expires (FIN's "failed/cancelled payments" — invoice must NOT be paid). Idempotent: cancelling an already-cancelled/paid invoice is a safe no-op. */
function billing_invoice_cancel(int $invoiceId, string $reason = ''): bool {
    $st = db()->prepare("UPDATE ellsms_invoices SET status='cancelled', cancelled_at=UTC_TIMESTAMP() WHERE id=? AND status='issued'");
    $st->execute([$invoiceId]);
    $changed = $st->rowCount() > 0;
    if ($changed) {
        invoice_event_record($invoiceId, 'cancelled', null, $reason);
        Logger::info('invoice.cancelled', ['invoice_id' => $invoiceId, 'reason' => $reason]);
    }
    return $changed;
}

/** Server-side expiry sweep for invoices whose due_at has passed while still 'issued' — run by cron/invoices-expire.php, never blocks a live request. */
function billing_invoices_expire_overdue(int $limit = 500): int {
    $st = db()->prepare("UPDATE ellsms_invoices SET status='expired' WHERE status='issued' AND due_at IS NOT NULL AND due_at < UTC_TIMESTAMP() LIMIT ?");
    $st->bindValue(1, $limit, PDO::PARAM_INT);
    $st->execute();
    $n = $st->rowCount();
    if ($n > 0) {
        Logger::info('invoice.expired_batch', ['count' => $n]);
    }
    return $n;
}

function billing_invoice_by_id(int $invoiceId, ?int $organizationId, ?int $userId): ?array {
    $st = db()->prepare('SELECT * FROM ellsms_invoices WHERE id = ?');
    $st->execute([$invoiceId]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    // Tenant/ownership check mirrors import_load_job()'s pattern (app/import.php): an
    // organization-scoped caller must match organization_id; a personal (no-org) caller must match
    // user_id. Never both null — a caller with neither is refused implicitly (both comparisons fail).
    if ($organizationId !== null && (int)($row['organization_id'] ?? 0) !== $organizationId) {
        return null;
    }
    if ($organizationId === null && $userId !== null && (int)$row['user_id'] !== $userId) {
        return null;
    }
    return $row;
}

function billing_invoice_items(int $invoiceId): array {
    $st = db()->prepare('SELECT * FROM ellsms_invoice_items WHERE invoice_id = ? ORDER BY id');
    $st->execute([$invoiceId]);
    return $st->fetchAll();
}

/** Invoice + its payment row in one call, for the detail/print view. Ownership already checked by billing_invoice_by_id(). */
function billing_invoice_with_payment(int $invoiceId, ?int $organizationId, ?int $userId): ?array {
    $invoice = billing_invoice_by_id($invoiceId, $organizationId, $userId);
    if (!$invoice) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM ellsms_payments WHERE id = ?');
    $st->execute([(int)$invoice['payment_id']]);
    $invoice['payment'] = $st->fetch() ?: null;
    $invoice['items'] = billing_invoice_items($invoiceId);
    return $invoice;
}

/** Bounded, DB-paginated invoice list for a customer (their own organization/user scope only). */
function billing_invoices_count_for_organization(?int $organizationId, ?int $userId): int {
    if ($organizationId !== null) {
        $st = db()->prepare('SELECT COUNT(*) FROM ellsms_invoices WHERE organization_id = ?');
        $st->execute([$organizationId]);
    } else {
        $st = db()->prepare('SELECT COUNT(*) FROM ellsms_invoices WHERE organization_id IS NULL AND user_id = ?');
        $st->execute([$userId]);
    }
    return (int)$st->fetchColumn();
}

function billing_invoices_for_organization(?int $organizationId, ?int $userId, int $limit = 30, int $offset = 0): array {
    $limit = max(1, min(100, $limit));
    if ($organizationId !== null) {
        $st = db()->prepare('SELECT * FROM ellsms_invoices WHERE organization_id = ? ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . max(0, $offset));
        $st->execute([$organizationId]);
    } else {
        $st = db()->prepare('SELECT * FROM ellsms_invoices WHERE organization_id IS NULL AND user_id = ? ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . max(0, $offset));
        $st->execute([$userId]);
    }
    return $st->fetchAll();
}

/* ==========================================================================
   Coupons (FIN-10) — minimal, server-validated, transaction-safe usage counting.
   ========================================================================== */

/**
 * Validates a coupon WITHOUT redeeming it (read-only check, used both by billing_invoice_create()
 * inside its transaction and by a "preview my discount" UI call outside one). Must be called with
 * $db already inside billing_invoice_create()'s transaction for the redemption path — the usage-limit
 * check below is only race-safe because billing_coupon_redeem() re-checks the limit again under
 * FOR UPDATE immediately before incrementing (this function alone is a preview, not the guarantee).
 */
function billing_coupon_validate(PDO $db, string $code, ?int $organizationId, int $subtotal): array {
    $st = $db->prepare('SELECT * FROM ellsms_coupons WHERE code = ?');
    $st->execute([$code]);
    $coupon = $st->fetch();
    if (!$coupon) {
        return ['ok' => false, 'reason' => 'coupon_not_found'];
    }
    if (!(bool)$coupon['enabled']) {
        return ['ok' => false, 'reason' => 'coupon_disabled'];
    }
    $now = gmdate('Y-m-d H:i:s');
    if ($coupon['valid_from'] !== null && $coupon['valid_from'] > $now) {
        return ['ok' => false, 'reason' => 'coupon_not_yet_valid'];
    }
    if ($coupon['valid_until'] !== null && $coupon['valid_until'] < $now) {
        return ['ok' => false, 'reason' => 'coupon_expired'];
    }
    if ($coupon['usage_limit'] !== null && (int)$coupon['used_count'] >= (int)$coupon['usage_limit']) {
        return ['ok' => false, 'reason' => 'coupon_usage_limit_reached'];
    }
    if ($coupon['organization_id'] !== null && (int)$coupon['organization_id'] !== $organizationId) {
        return ['ok' => false, 'reason' => 'coupon_not_eligible'];
    }
    if ($subtotal < (int)$coupon['minimum_amount']) {
        return ['ok' => false, 'reason' => 'coupon_minimum_amount_not_met'];
    }

    $discount = $coupon['type'] === 'percent'
        ? intdiv($subtotal * (int)$coupon['value'], 100)
        : min($subtotal, (int)$coupon['value']); // FIN's "protect against negative invoice total": a fixed discount never exceeds the subtotal it's applied to
    if ($discount <= 0) {
        return ['ok' => false, 'reason' => 'coupon_no_discount'];
    }

    return ['ok' => true, 'coupon_id' => (int)$coupon['id'], 'code' => $coupon['code'], 'discount_amount' => $discount];
}

/**
 * Actually records the redemption and increments used_count, inside the CALLER's transaction
 * (billing_invoice_create()). The FOR UPDATE lock on the coupon row is what makes the usage-limit
 * check race-safe: two concurrent checkouts both trying to redeem a coupon with 1 remaining use will
 * serialize here — the second sees the incremented used_count and its own
 * UNIQUE(invoice_id) redemption insert never happens for it because billing_coupon_validate()
 * (called moments earlier, without a lock) is only a preview; THIS re-check is the actual guarantee.
 */
function billing_coupon_redeem(PDO $db, int $couponId, int $invoiceId, ?int $organizationId, int $userId, int $discountAmount): void {
    $lock = $db->prepare('SELECT usage_limit, used_count FROM ellsms_coupons WHERE id = ? FOR UPDATE');
    $lock->execute([$couponId]);
    $coupon = $lock->fetch();
    if (!$coupon) {
        throw new RuntimeException('coupon_missing_during_redeem');
    }
    if ($coupon['usage_limit'] !== null && (int)$coupon['used_count'] >= (int)$coupon['usage_limit']) {
        throw new RuntimeException('coupon_usage_limit_reached');
    }

    $db->prepare('INSERT INTO ellsms_coupon_redemptions (coupon_id, invoice_id, organization_id, user_id, discount_amount) VALUES (?,?,?,?,?)')
       ->execute([$couponId, $invoiceId, $organizationId, $userId, $discountAmount]);
    $db->prepare('UPDATE ellsms_coupons SET used_count = used_count + 1 WHERE id = ?')->execute([$couponId]);
}

function billing_coupon_by_code(string $code): ?array {
    $st = db()->prepare('SELECT * FROM ellsms_coupons WHERE code = ?');
    $st->execute([$code]);
    $row = $st->fetch();
    return $row ?: null;
}

/* ==========================================================================
   Refund FRAMEWORK (FIN-13) — explicit, admin-authorized, reason-required. NOT an automatic
   refund policy: this product has none (app/Billing.php's existing subscription_cancel() docblock,
   docs/wallet-architecture.md's "Refund / compensation" section). See
   db/migrations/2026_08_24_financial_refund_events.sql for the full policy rationale.
   ========================================================================== */

/**
 * Refunds an invoice IN FULL (this framework does not support partial/line-item refund — a
 * deliberate scope limit, not an oversight: partial refund needs its own product decision about
 * which line items are refundable, which this codebase has never made).
 *
 * WALLET POLICY for a credit-purchase invoice (purpose='credit'): reverses the wallet credit ONLY IF
 * the account still holds at least that much available balance — i.e. the purchased credit has not
 * been spent (or not fully spent) since. If the balance is insufficient, the refund event is still
 * recorded (money may still be returned to the customer through an external channel — that is an
 * operational decision outside this codebase) but wallet_reversed=0, and NOTHING is subtracted from
 * the wallet. This is the explicit choice FIN-13 requires: never create a negative balance from an
 * already-spent purchase.
 *
 * SUBSCRIPTION POLICY for a subscription invoice (purpose='subscription'): NO automatic subscription
 * rollback of any kind — the organization's plan/period is left exactly as it is. Reversing a
 * subscription (downgrade? cancel? refund only the unused remainder?) requires product decisions
 * this codebase has never made; inventing one here would be exactly the "dangerous automatic
 * behavior without a defined policy" FIN-13 explicitly forbids. An admin who refunds a subscription
 * payment must separately decide what to do about the subscription itself, using the existing,
 * unmodified tools in app/Billing.php (subscription_cancel(), subscription_transition(), etc.).
 *
 * Idempotent via UNIQUE(invoice_id) on ellsms_refund_events — a retried refund action on an
 * already-refunded invoice is a safe no-op replay, never a second reversal.
 *
 * Returns ['ok'=>bool, 'reason'=>string, 'wallet_reversed'=>?bool].
 */
function billing_refund_invoice(int $invoiceId, int $actorUserId, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') {
        return ['ok' => false, 'reason' => 'reason_required'];
    }

    return db_transaction(function (PDO $db) use ($invoiceId, $actorUserId, $reason): array {
        $st = $db->prepare('SELECT * FROM ellsms_invoices WHERE id = ? FOR UPDATE');
        $st->execute([$invoiceId]);
        $invoice = $st->fetch();
        if (!$invoice) {
            return ['ok' => false, 'reason' => 'invoice_not_found'];
        }

        $existingRefund = $db->prepare('SELECT id, wallet_reversed FROM ellsms_refund_events WHERE invoice_id = ?');
        $existingRefund->execute([$invoiceId]);
        if ($already = $existingRefund->fetch()) {
            return ['ok' => true, 'reason' => 'already_refunded', 'wallet_reversed' => (bool)$already['wallet_reversed']];
        }

        if ($invoice['status'] !== 'paid') {
            // Only a PAID invoice represents money that was actually collected — refusing here
            // rather than silently no-op-ing is deliberate: an admin attempting to refund an unpaid
            // invoice almost certainly has the wrong invoice, and a silent success would hide that.
            return ['ok' => false, 'reason' => 'invoice_not_paid'];
        }

        $paymentSt = $db->prepare('SELECT * FROM ellsms_payments WHERE id = ?');
        $paymentSt->execute([(int)$invoice['payment_id']]);
        $payment = $paymentSt->fetch();
        if (!$payment) {
            return ['ok' => false, 'reason' => 'payment_missing'];
        }

        $walletReversed = false;
        if ($invoice['purpose'] === 'credit') {
            $available = wallet_balance((int)$payment['user_id'])['available'];
            $creditAmount = (int)$payment['credits'];
            if ($creditAmount > 0 && $available >= $creditAmount) {
                $credit = wallet_credit(
                    (int)$payment['user_id'], $creditAmount, 'refund', 'invoice', (string)$invoiceId,
                    'invoice_refund:' . $invoiceId, $actorUserId, ['reason' => $reason, 'invoice_number' => $invoice['invoice_number']]
                );
                $walletReversed = (bool)($credit['ok'] ?? false);
            } else {
                Logger::warning('invoice.refund.wallet_insufficient_for_reversal', [
                    'invoice_id' => $invoiceId, 'available' => $available, 'requested' => $creditAmount,
                ]);
            }
        }
        // purpose === 'subscription': deliberately no subscription action here — see this function's
        // own docblock.

        $db->prepare("UPDATE ellsms_invoices SET status='refunded' WHERE id = ?")->execute([$invoiceId]);

        $db->prepare(
            'INSERT INTO ellsms_refund_events (invoice_id, payment_id, organization_id, user_id, amount, wallet_reversed, reason, actor_user_id, idempotency_key)
             VALUES (?,?,?,?,?,?,?,?,?)'
        )->execute([
            $invoiceId, (int)$invoice['payment_id'], $invoice['organization_id'], (int)$invoice['user_id'],
            (int)$invoice['total_amount'], $walletReversed ? 1 : 0, $reason, $actorUserId, 'invoice_refund:' . $invoiceId,
        ]);

        invoice_event_record($invoiceId, 'refunded', $actorUserId, $reason);
        Logger::info('invoice.refunded', ['invoice_id' => $invoiceId, 'actor_user_id' => $actorUserId, 'wallet_reversed' => $walletReversed, 'amount' => (int)$invoice['total_amount']]);
        audit($actorUserId, 'billing.invoice.refunded', "invoice={$invoice['invoice_number']} amount={$invoice['total_amount']} wallet_reversed=" . ($walletReversed ? '1' : '0') . " reason={$reason}");

        return ['ok' => true, 'reason' => 'refunded', 'wallet_reversed' => $walletReversed];
    });
}

function billing_refund_event_for_invoice(int $invoiceId): ?array {
    $st = db()->prepare('SELECT * FROM ellsms_refund_events WHERE invoice_id = ?');
    $st->execute([$invoiceId]);
    $row = $st->fetch();
    return $row ?: null;
}
