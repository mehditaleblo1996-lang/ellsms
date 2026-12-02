<?php
/**
 * ELLSMS — credit purchase and the operator report in the Android app (docs/mobile-app.md
 * «Credit purchase» and «Operator report»).
 *
 * Purchase: the app shows the amount / packages / VAT natively and starts an online payment exactly as
 * public/buy-credit.php does (payment_start_online_credit_purchase()). The gateway itself runs inside
 * the app's web view: the app opens /mobile/pay?payment_id=… (public/mobile-pay.php) through the one-time /mobile/sso
 * hand-off, that page sends the (now signed-in) web view to the gateway, and the gateway returns to the
 * panel's usual callback page, which verifies and credits the wallet. The app then reads the result with
 * GET /purchase/{id}. Manual methods (card, account, cash, cheque) stay on the web page.
 *
 * Operator report: the summary of public/operator-reports.php («همه» view): per operator, messages sent
 * and received (and for platform admins every status), from app/Reports/OperatorReport.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/Payment/PaymentGateway.php';
require_once __DIR__ . '/Reports/OperatorReport.php';

const MOBILE_PAYMENT_STATUS_FA = ['pending' => 'در انتظار پرداخت', 'verification_failed' => 'در حال بررسی مجدد', 'paid' => 'موفق', 'failed' => 'ناموفق'];

function mobile_purchase_gate(array $me): void {
    mobile_require_menu($me, 'buy_credit');
    mobile_require_permission($me, Permissions::WALLET_VIEW);
    mobile_require_permission($me, Permissions::PAYMENTS_VIEW);
}

function mobile_payment_payload(array $p, ?array $manual = null): array {
    $status = (string)$p['status'];
    $label = MOBILE_PAYMENT_STATUS_FA[$status] ?? $status;
    if ($manual !== null && $manual['review_state'] === 'pending') { $label = 'در انتظار بررسی'; $status = 'review'; }
    elseif ($manual !== null && $manual['review_state'] === 'rejected') { $label = 'ردشده'; $status = 'failed'; }
    return [
        'id' => (int)$p['id'],
        'method' => manual_payment_method_label((string)($p['gateway'] ?? 'zarinpal')),
        'credits' => (int)$p['credits'],
        'amount' => (int)$p['amount_rial'],
        'status' => $status,
        'status_label' => $label,
        'ref' => (string)($manual['document_number'] ?? ($p['ref_id'] ?? '') ?: ''),
        'invoice_id' => !empty($p['invoice_id']) ? (int)$p['invoice_id'] : null,
        'at' => jdate((string)$p['created_at']),
    ];
}

/** GET /purchase — minimum, packages, VAT, the gateway, and the user's recent payments. */
function mobile_handle_purchase_meta(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_purchase_gate($me);
    $st = db()->prepare('SELECT * FROM ellsms_payments WHERE user_id = ? ORDER BY id DESC LIMIT 20');
    $st->execute([(int)$me['id']]);
    $payments = $st->fetchAll();
    $manual = manual_payments_for_payments(array_column($payments, 'id'));
    mobile_ok([
        'balance' => wallet_balance((int)$me['id']),
        'min' => (int)setting('min_credit_purchase', '100000'),
        'packages' => array_values(array_filter(array_map('intval', explode(',', (string)setting('credit_packages', ''))))),
        'tax_percent' => billing_tax_percent(),
        'gateway_label' => payment_gateway_label(payment_gateway_name()),
        'manual_available' => manual_payment_options_for((int)$me['id']) !== [],
        'payments' => array_map(static fn(array $p): array => mobile_payment_payload($p, $manual[(int)$p['id']] ?? null), $payments),
    ]);
}

/**
 * POST /purchase — {credits, preview?}. preview → {credits, tax, total} without creating anything;
 * otherwise starts the online payment and answers {payment_id, invoice_id, total, pay_path}.
 */
function mobile_handle_purchase(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_purchase_gate($me);
    $credits = max(0, (int)str_replace([',', '٬'], '', from_persian_digits(mobile_str($ctx['body'], 'credits', 20))));
    $min = (int)setting('min_credit_purchase', '100000');
    if ($credits < $min) {
        mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'حداقل مبلغ خرید ' . to_persian_digits(number_format($min)) . ' ریال است.', ['credits' => 'min']);
    }
    if ($credits > 100_000_000_000) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'مبلغ خرید بیش از حد مجاز است.', ['credits' => 'max']);
    if (!empty($ctx['body']['preview'])) {
        $tax = billing_calculate_tax($credits, billing_tax_percent());
        mobile_ok(['credits' => $credits, 'tax' => $tax, 'total' => $credits + $tax]);
        return;
    }
    $r = payment_start_online_credit_purchase($me, $credits);
    if (!$r['ok']) mobile_fail(502, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    mobile_ok([
        'payment_id' => (int)$r['payment_id'],
        'invoice_id' => (int)$r['invoice_id'],
        'total' => (int)$r['total'],
        'pay_path' => '/mobile/pay?payment_id=' . (int)$r['payment_id'],
    ], [], 201);
}

/** GET /purchase/{id} — one of the user's payments (the app reads the result after the gateway). */
function mobile_handle_purchase_get(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_purchase_gate($me);
    $st = db()->prepare('SELECT * FROM ellsms_payments WHERE id = ? AND user_id = ?');
    $st->execute([(int)$params['id'], (int)$me['id']]);
    $p = $st->fetch();
    if (!$p) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'پرداخت پیدا نشد.');
    $manual = manual_payments_for_payments([(int)$p['id']]);
    mobile_ok(mobile_payment_payload($p, $manual[(int)$p['id']] ?? null) + ['balance' => wallet_balance((int)$me['id'])]);
}

/* ==========================================================================
   Operator report
   ========================================================================== */

/** GET /reports/operators?from=&to=&sender= — Gregorian Y-m-d (Tehran), default the last 30 days. */
function mobile_handle_operator_report(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'operator_reports', 'reports');
    mobile_require_permission($me, Permissions::REPORTS_VIEW);
    $admin = mobile_is_admin($me);
    $from = mobile_date($_GET['from'] ?? null) ?? date('Y-m-d', strtotime('-29 day'));
    $to = mobile_date($_GET['to'] ?? null) ?? date('Y-m-d');
    if ($from > $to) [$from, $to] = [$to, $from];
    $senderRaw = trim((string)($_GET['sender'] ?? ''));
    $sender = $senderRaw !== '' ? normalize_originator($senderRaw) : null;
    $showDelivery = delivery_status_visible($me);

    $asOf = null;
    $parts = null;
    $counts = operator_report_counts(operator_report_scope($me, $admin, 0), $from, $to, $sender, null, hidden_messages_apply_to_viewer(), $asOf, $parts);
    $rows = [];
    $total = ['sent' => 0, 'received' => 0, 'parts' => 0];
    $statusTotal = array_fill_keys(array_keys(OPERATOR_REPORT_STATUSES), 0);
    foreach (array_values(operator_report_operator_order($counts)) as $i => $op) {
        $statuses = operator_report_statuses($counts[$op] ?? []);
        if (array_sum($statuses) === 0) continue;
        $d = operator_report_derive($statuses);
        $p = operator_report_derive(operator_report_statuses($parts[$op] ?? []));
        $row = [
            // operator_label() is the page's HTML (logo + name); the app wants the plain name.
            'name' => $op === OPERATOR_REPORT_UNKNOWN ? 'نامشخص' : html_entity_decode(trim(strip_tags(operator_label($op, $op))), ENT_QUOTES, 'UTF-8'),
            'color' => OPERATOR_REPORT_PALETTE[$i % count(OPERATOR_REPORT_PALETTE)],
            'sent' => $d['total_sent'],
            'received' => $showDelivery ? $d['received'] : null,
            'parts' => $p['total_sent'],
        ];
        if ($admin) {
            $row['statuses'] = [];
            foreach (OPERATOR_REPORT_STATUSES as $k => $label) if ($statuses[$k] > 0) $row['statuses'][] = ['key' => $k, 'label' => $label, 'count' => $statuses[$k]];
        }
        foreach ($statuses as $k => $n) $statusTotal[$k] += $n;
        $total['sent'] += $d['total_sent'];
        $total['received'] += $d['received'];
        $total['parts'] += $p['total_sent'];
        $rows[] = $row;
    }
    if (!$showDelivery) $total['received'] = null;
    $statusList = [];
    if ($admin) foreach (OPERATOR_REPORT_STATUSES as $k => $label) if ($statusTotal[$k] > 0) $statusList[] = ['key' => $k, 'label' => $label, 'count' => $statusTotal[$k], 'color' => OPERATOR_REPORT_STATUS_COLORS[$k] ?? '#94a3b8'];
    mobile_ok([
        'from' => $from,
        'to' => $to,
        'as_of' => $asOf !== null ? jdate_from_utc($asOf) : null,
        'operators' => $rows,
        'total' => $total,
        'statuses' => $statusList,
        'lines' => $admin ? [] : array_values(array_filter(allowed_originators($me), static fn($n) => $n !== '*')),
    ]);
}
