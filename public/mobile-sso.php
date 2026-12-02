<?php
/**
 * /mobile/sso?code=… — opens a panel page inside the Android app's web view as the signed-in app user
 * (docs/mobile-app.md). The app gets the one-time, 60-second code from POST /api/mobile/v1/web-session;
 * this page uses it once, starts an ordinary panel session for that user (exactly what a password
 * sign-in does), and redirects to the requested local page. An expired, used or unknown code — or one
 * whose device was signed out — lands on the sign-in page.
 */
require_once __DIR__ . '/../app/backend.php';
require_once __DIR__ . '/../app/MobileApp.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

// Only the app's own web view may use a code: a link planted in an ordinary browser must not sign that
// browser into someone else's account. The code is not consumed on a refused request.
$grant = mobile_api_enabled() && mobile_app_request() ? mobile_web_code_consume((string)($_GET['code'] ?? '')) : null;
if ($grant === null) {
    Logger::warning('mobile.sso.refused', ['ip' => client_ip()]);
    redirect('/login');
}
$u = backend_find_user_by_id($grant['user_id']);
if (!$u || !$u['active'] || $u['deleted'] || !$u['panel_access'] || customer_account_block_reason($grant['user_id']) !== null) {
    redirect('/login');
}

// A fresh session for this user, as public/login.php does after the password (and 2FA).
$_SESSION = [];
session_regenerate_id(true);
$_SESSION['uid'] = $grant['user_id'];
session_mark_authenticated();
audit($grant['user_id'], 'mobile.sso', $grant['target']);
redirect($grant['target']);
