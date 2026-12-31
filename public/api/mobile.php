<?php
/**
 * ELLSMS mobile API — the one front controller for /api/mobile/v1/* (docs/mobile-app.md).
 *
 * The Android app's own API, separate from the public customer API (/api/v1, API keys): the app
 * signs in with the panel username and password and then sends `Authorization: Bearer ellm_…`
 * (app/MobileApp.php). No PHP session is started; the signed-in user is put in an in-memory
 * $_SESSION['uid'] so every panel helper (current_user(), current_organization(), menu access, …)
 * sees exactly the user the panel would. Handlers live in app/MobileApi.php.
 *
 * Off with MOBILE_API_ENABLED=0 (every route then answers 503).
 */

declare(strict_types=1);

defined('ELLSMS_NO_SESSION') || define('ELLSMS_NO_SESSION', true);
require_once __DIR__ . '/../../app/backend.php';
require_once __DIR__ . '/../../app/Api/Response.php';
require_once __DIR__ . '/../../app/Api/Request.php';
require_once __DIR__ . '/../../app/Api/Auth.php';
require_once __DIR__ . '/../../app/Api/Router.php';
require_once __DIR__ . '/../../app/MobileApi.php';
require_once __DIR__ . '/../../app/MobileBulk.php';
require_once __DIR__ . '/../../app/MobileRegional.php';
require_once __DIR__ . '/../../app/MobilePurchase.php';
require_once __DIR__ . '/../../app/MobileAdmin.php';

Logger::setCliMirror(false);
$_SESSION = [];
send_context(['channel' => 'panel']);

if (!mobile_api_enabled()) {
    ApiResponse::error(503, ApiResponse::CODE_SERVICE_UNAVAILABLE, 'اپلیکیشن موبایل روی این سرور فعال نیست.');
    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = rtrim((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
const MOBILE_PUBLIC = 'public';

$router = new ApiRouter();
$p = '/api/mobile/v1';
// Without a token (sign-in).
$router->map('GET',    "$p/info",                     'mobile_handle_info', MOBILE_PUBLIC);
$router->map('POST',   "$p/auth/login",               'mobile_handle_login', MOBILE_PUBLIC);
$router->map('POST',   "$p/auth/mfa/send",            'mobile_handle_mfa_send', MOBILE_PUBLIC);
$router->map('POST',   "$p/auth/mfa/verify",          'mobile_handle_mfa_verify', MOBILE_PUBLIC);
// With a token.
$router->map('POST',   "$p/auth/logout",              'mobile_handle_logout');
$router->map('GET',    "$p/me",                       'mobile_handle_me');
$router->map('GET',    "$p/menu",                     'mobile_handle_menu');
$router->map('POST',   "$p/web-session",              'mobile_handle_web_session');
$router->map('GET',    "$p/devices",                  'mobile_handle_devices');
$router->map('DELETE', "$p/devices/{id}",             'mobile_handle_device_revoke');
$router->map('GET',    "$p/dashboard",                'mobile_handle_dashboard');
$router->map('GET',    "$p/poll",                     'mobile_handle_poll');
$router->map('GET',    "$p/lines",                    'mobile_handle_lines');
$router->map('POST',   "$p/send/estimate",            'mobile_handle_send_estimate');
$router->map('POST',   "$p/send",                     'mobile_handle_send');
$router->map('GET',    "$p/schedules",                'mobile_handle_schedules');
$router->map('POST',   "$p/schedules/{id}/cancel",    'mobile_handle_schedule_cancel');
$router->map('GET',    "$p/messages/sent",            'mobile_handle_sent');
$router->map('GET',    "$p/messages/sent/{ref}",      'mobile_handle_sent_detail');
$router->map('GET',    "$p/messages/received",        'mobile_handle_received');
$router->map('GET',    "$p/contacts",                 'mobile_handle_contacts');
$router->map('POST',   "$p/contacts",                 'mobile_handle_contact_create');
$router->map('PATCH',  "$p/contacts/{id}",            'mobile_handle_contact_update');
$router->map('DELETE', "$p/contacts/{id}",            'mobile_handle_contact_delete');
$router->map('GET',    "$p/wallet",                   'mobile_handle_wallet');
$router->map('GET',    "$p/notifications",            'mobile_handle_notifications');
$router->map('POST',   "$p/notifications/read-all",   'mobile_handle_notifications_read_all');
$router->map('POST',   "$p/notifications/{id}/read",  'mobile_handle_notification_read');
$router->map('GET',    "$p/tickets",                  'mobile_handle_tickets');
$router->map('POST',   "$p/tickets",                  'mobile_handle_ticket_create');
$router->map('GET',    "$p/tickets/{id}",             'mobile_handle_ticket');
$router->map('POST',   "$p/tickets/{id}/reply",       'mobile_handle_ticket_reply');
$router->map('POST',   "$p/tickets/{id}/status",      'mobile_handle_ticket_status');
$router->map('GET',    "$p/admin/overview",           'mobile_handle_admin_overview');
$router->map('GET',    "$p/admin/alerts",             'mobile_handle_admin_alerts');
$router->map('GET',    "$p/admin/users",              'mobile_handle_admin_users');
// The platform admin's monitors, one user and its actions (app/MobileAdmin.php).
$router->map('POST',   "$p/admin/alerts/{id}/ack",              'mobile_handle_admin_alert_ack');
$router->map('GET',    "$p/admin/api-monitor",                  'mobile_handle_admin_api_monitor');
$router->map('GET',    "$p/admin/queues",                       'mobile_handle_admin_queues');
$router->map('GET',    "$p/admin/users/{id}",                   'mobile_handle_admin_user');
$router->map('POST',   "$p/admin/users/{id}/credit",            'mobile_handle_admin_user_credit');
$router->map('POST',   "$p/admin/users/{id}/password",          'mobile_handle_admin_user_password');
$router->map('POST',   "$p/admin/users/{id}/settings",          'mobile_handle_admin_user_setting');
$router->map('POST',   "$p/admin/users/{id}/min-purchase",      'mobile_handle_admin_user_min_purchase');
$router->map('POST',   "$p/admin/users/{id}/revoke",            'mobile_handle_admin_user_revoke');
// Bulk sending (app/MobileBulk.php): a file from the phone, a group or a list — same text, p2p or smart.
$router->map('POST',   "$p/uploads",                  'mobile_handle_upload');
$router->map('POST',   "$p/bulk",                     'mobile_handle_bulk');
$router->map('GET',    "$p/imports/{id}",             'mobile_handle_import');
$router->map('POST',   "$p/imports/{id}/confirm",     'mobile_handle_import_confirm');
$router->map('POST',   "$p/imports/{id}/cancel",      'mobile_handle_import_cancel');
$router->map('GET',    "$p/bulk-jobs",                'mobile_handle_bulk_jobs');
$router->map('GET',    "$p/bulk-jobs/{id}",           'mobile_handle_bulk_job');
$router->map('POST',   "$p/bulk-jobs/{id}/cancel",    'mobile_handle_bulk_job_cancel');
// Targeted sending (app/MobileRegional.php): by postal code, regional (Vesal), LBA on the map.
$router->map('GET',    "$p/aimed",                          'mobile_handle_aimed_meta');
$router->map('GET',    "$p/aimed/provinces/{code}/cities",  'mobile_handle_aimed_cities');
$router->map('POST',   "$p/aimed/count",                    'mobile_handle_aimed_count');
$router->map('POST',   "$p/aimed/requests",                 'mobile_handle_aimed_create');
$router->map('GET',    "$p/aimed/requests/{id}",            'mobile_handle_aimed_get');
$router->map('POST',   "$p/aimed/requests/{id}/confirm",    'mobile_handle_aimed_confirm');
$router->map('POST',   "$p/aimed/requests/{id}/cancel",     'mobile_handle_aimed_cancel');
$router->map('GET',    "$p/regional",                       'mobile_handle_regional_meta');
$router->map('GET',    "$p/regional/provinces/{code}/cities", 'mobile_handle_regional_cities');
$router->map('POST',   "$p/regional/count",                 'mobile_handle_regional_count');
$router->map('POST',   "$p/regional/requests",              'mobile_handle_regional_create');
$router->map('POST',   "$p/regional/requests/{id}/confirm", 'mobile_handle_regional_confirm');
$router->map('POST',   "$p/regional/requests/{id}/cancel",  'mobile_handle_regional_cancel');
$router->map('GET',    "$p/lba",                            'mobile_handle_lba_meta');
$router->map('POST',   "$p/lba/requests",                   'mobile_handle_lba_create');
$router->map('GET',    "$p/lba/requests/{id}",              'mobile_handle_lba_get');
$router->map('POST',   "$p/lba/requests/{id}/send",         'mobile_handle_lba_send');
$router->map('DELETE', "$p/lba/requests/{id}",              'mobile_handle_lba_delete');
// Credit purchase and the operator report (app/MobilePurchase.php).
$router->map('GET',    "$p/purchase",                       'mobile_handle_purchase_meta');
$router->map('POST',   "$p/purchase",                       'mobile_handle_purchase');
$router->map('GET',    "$p/purchase/{id}",                  'mobile_handle_purchase_get');
$router->map('GET',    "$p/reports/operators",              'mobile_handle_operator_report');

$route = $router->dispatch($method, $path);
if (!$route['matched']) {
    ApiResponse::error(404, ApiResponse::CODE_NOT_FOUND, 'Route not found.');
    exit;
}

$started = microtime(true);
$ctx = ['me' => null, 'token' => null, 'body' => []];
try {
    // A generous per-IP ceiling for every call, signed in or not.
    if (!rate_limit_hit(rate_limit_bucket('mobile_api', 'ip', client_ip()), rate_limit_config('MOBILE_API_RATE_LIMIT_PER_MINUTE', 240), 60)) {
        header('Retry-After: 60');
        mobile_fail(429, ApiResponse::CODE_RATE_LIMITED, 'درخواست‌ها بیش از حد مجاز بود؛ کمی بعد دوباره تلاش کنید.');
    }

    if ($route['scope'] !== MOBILE_PUBLIC) {
        $header = ApiAuth::authorizationHeader();
        $token = ($header !== null && preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m)) ? mobile_token_authenticate($m[1]) : null;
        if ($token === null) {
            mobile_fail(401, ApiResponse::CODE_UNAUTHENTICATED, 'نشست شما به پایان رسیده است؛ دوباره وارد شوید.');
        }
        $_SESSION['uid'] = (int)$token['user_id'];
        session_bind_password_version((int)$token['user_id']);
        $me = current_user();
        if (!$me) {
            mobile_fail(401, ApiResponse::CODE_UNAUTHENTICATED, 'نشست شما به پایان رسیده است؛ دوباره وارد شوید.');
        }
        $org = current_organization();
        if ($org) $me['organization_id'] = (int)$org['organization_id'];
        $ctx['me'] = $me;
        $ctx['token'] = $token;
        // The token and its active panel user were both verified above.
        require_once __DIR__ . '/../../app/Observability/ApiMonitor.php';
        api_monitor_emit_user((int)$token['user_id'], 'mobile', $org ? (int)$org['organization_id'] : 0);
    }

    // A file upload is multipart/form-data (read through $_FILES), every other write is JSON.
    $isUpload = $route['handler'] === 'mobile_handle_upload';
    if (in_array($method, ['POST', 'PATCH', 'PUT'], true) && !$isUpload) {
        $body = ApiRequest::jsonBody(true);
        if (!$body['ok']) {
            mobile_fail($body['status'], $body['code'], $body['message']);
        }
        $ctx['body'] = $body['data'];
    }

    ($route['handler'])($ctx, $route['params']);
} catch (MobileApiError $e) {
    ApiResponse::error($e->status, $e->errorCode, $e->getMessage(), $e->fields);
} catch (Throwable $e) {
    Logger::error('mobile.api.unhandled', ['path' => $path, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    ApiResponse::error(500, ApiResponse::CODE_INTERNAL_ERROR, 'خطای داخلی سرور؛ لطفاً کمی بعد دوباره تلاش کنید.');
}

Logger::info('mobile.api.request', [
    'method' => $method,
    'path' => preg_replace('#/\d+(?=/|$)#', '/{id}', $path),
    'status' => http_response_code(),
    'user_id' => $ctx['me']['id'] ?? null,
    'duration_ms' => (int)round((microtime(true) - $started) * 1000),
]);
