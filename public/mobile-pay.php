<?php
/**
 * /mobile/pay?payment_id=… (rewritten to this file) — the Android app's hand-off to the payment gateway (docs/mobile-app.md
 * «Credit purchase»). The app starts the payment with POST /api/mobile/v1/purchase and opens this page
 * in its web view through /mobile/sso, so the web view is signed in when the gateway returns to the
 * panel's callback page. Only the user's own payment that is still waiting for the gateway is sent on.
 */
require_once __DIR__ . '/../app/Payment/PaymentGateway.php';
$me = require_login();
header('Cache-Control: no-store');

$st = db()->prepare("SELECT * FROM ellsms_payments WHERE id = ? AND user_id = ? AND status = 'pending' AND authority IS NOT NULL AND authority <> ''");
$st->execute([(int)($_GET['payment_id'] ?? 0), (int)$me['id']]);
$payment = $st->fetch();
if (!$payment) {
    flash('error', 'این پرداخت پیدا نشد یا دیگر قابل پرداخت نیست.');
    redirect('/buy-credit.php');
}
redirect(payment_gateway_redirect_url((string)($payment['gateway'] ?? 'zarinpal'), (string)$payment['authority']));
