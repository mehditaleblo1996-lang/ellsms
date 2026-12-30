<?php
/**
 * ELLSMS public API — the ONE front controller for every /api/v1/* route (Phase 12, STEP 4/57).
 *
 * docker/Dockerfile rewrites every /api/v1/... request here (REQUEST_URI stays intact, no PATH_INFO
 * dependency). No HTML rendering happens anywhere in this file or anything it calls — pure JSON in,
 * pure JSON out, via app/Api/Response.php's ApiResponse so the response shape can never drift
 * between endpoints.
 *
 * Request lifecycle, in order:
 *   1. API_ENABLED gate (STEP 57 — OFF by default for existing installs)
 *   2. route match (structural 404/405, independent of auth — STEP 4)
 *   3. bearer-token authentication (app/Api/Auth.php, Invariant C/L)
 *   4. rate limiting (app/Api/RateLimit.php, STEP 14)
 *   5. optional organization IP/CIDR allowlist (issue #24 — OFF by default)
 *   6. scope enforcement (Invariant D — fail closed for a missing/unknown scope)
 *   7. body parsing with size/content-type limits (app/Api/Request.php, STEP 15)
 *   8. handler dispatch (app/Api/Handlers/*.php)
 *   9. audit log line (STEP 25)
 */

declare(strict_types=1);

// app/backend.php (not just bootstrap.php) -- dispatch_message()/bulk_queue_job() used by the
// messages/bulk-jobs handlers live there; it requires bootstrap.php itself, same as cron/worker.php.
require_once __DIR__ . '/../../app/backend.php';
require_once __DIR__ . '/../../app/Api/Response.php';
require_once __DIR__ . '/../../app/Api/Request.php';
require_once __DIR__ . '/../../app/Api/Auth.php';
require_once __DIR__ . '/../../app/Api/CounterBuffer.php';
require_once __DIR__ . '/../../app/Api/RateLimit.php';
require_once __DIR__ . '/../../app/Api/Router.php';
require_once __DIR__ . '/../../app/Api/Handlers/Meta.php';
require_once __DIR__ . '/../../app/Api/Handlers/Messages.php';
require_once __DIR__ . '/../../app/Api/Handlers/DeliveryState.php';
require_once __DIR__ . '/../../app/Api/Handlers/BulkJobs.php';
require_once __DIR__ . '/../../app/Api/Handlers/Contacts.php';
require_once __DIR__ . '/../../app/Api/Handlers/Balance.php';
require_once __DIR__ . '/../../app/Api/Handlers/Webhooks.php';
require_once __DIR__ . '/../../app/Api/Handlers/Preview.php';
require_once __DIR__ . '/../../app/Api/Handlers/Voice.php';
require_once __DIR__ . '/../../app/Api/Handlers/WebEngage.php';
require_once __DIR__ . '/../../app/Api/Handlers/SharedOtp.php';
require_once __DIR__ . '/../../app/Api/Handlers/SharedService.php';
require_once __DIR__ . '/../../app/Api/Handlers/Telegram.php';
require_once __DIR__ . '/../../app/Api/Handlers/WhatsApp.php';
require_once __DIR__ . '/../../app/Api/Handlers/AimedBulk.php';
require_once __DIR__ . '/../../app/Api/Handlers/Bale.php';

Logger::setCliMirror(false); // pure JSON stdout even if this ever runs under `php -S` for testing (Phase 11 precedent)

$startedAt = microtime(true);
// «عامل ارسال پیام»: every message sent from this request is an API send (app/SendContext.php).
send_context(['channel' => 'api']);

$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
// WebEngage dictates its own response shape ({"status":"sms_rejected","statusCode":N,...}), so every
// error on its route, from the very first gate on, is rendered that way (app/Api/Handlers/WebEngage.php).
$isWebEngage = $path === WEBENGAGE_API_PATH;
if ($isWebEngage) {
    ApiResponse::setErrorRenderer('webengage_render_api_error');
}

if ((env('API_ENABLED', '0') ?? '0') !== '1') {
    ApiResponse::error(503, ApiResponse::CODE_SERVICE_UNAVAILABLE, 'The public API is not enabled on this deployment.');
    exit;
}

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
// Bounded for metrics only (issue #14) -- the raw REQUEST_METHOD header is client-controlled and a
// caller could send an arbitrary token; every route this router actually registers only ever uses
// one of these five, so anything else collapses to 'other' rather than becoming a new label value.
$metricMethod = in_array($method, ['GET', 'POST', 'PATCH', 'DELETE', 'PUT'], true) ? $method : 'other';

$router = new ApiRouter();
$router->map('GET',   '/api/v1/me',                          'api_handle_me');
$router->map('GET',   '/api/v1/organization',                'api_handle_organization');
// Preview routes are declared BEFORE their create counterparts so the more specific literal path
// wins — `/api/v1/messages/{id}` would otherwise capture "preview" as an id.
$router->map('POST',  '/api/v1/messages/preview',             'api_handle_messages_preview', ApiScopes::MESSAGES_SEND);
$router->map('POST',  '/api/v1/bulk-jobs/preview',            'api_handle_bulk_jobs_preview', ApiScopes::BULK_WRITE);
$router->map('POST',  '/api/v1/messages',                    'api_handle_messages_send', ApiScopes::MESSAGES_SEND);
$router->map('GET',   '/api/v1/messages/{id}',                'api_handle_messages_get', ApiScopes::MESSAGES_READ);
$router->map('GET',   '/api/v1/messages/{id}/state',          'api_handle_messages_state', ApiScopes::MESSAGES_READ);
// The state routes also answer POST (same scope, same answer) for clients that can only POST.
$router->map('POST',  '/api/v1/messages/{id}/state',          'api_handle_messages_state', ApiScopes::MESSAGES_READ);
$router->map('POST',  '/api/v1/bulk-jobs',                   'api_handle_bulk_jobs_create', ApiScopes::BULK_WRITE);
$router->map('GET',   '/api/v1/bulk-jobs/{id}',               'api_handle_bulk_jobs_get', ApiScopes::BULK_READ);
$router->map('GET',   '/api/v1/bulk-jobs/{id}/state',         'api_handle_bulk_jobs_state', ApiScopes::BULK_READ);
$router->map('POST',  '/api/v1/bulk-jobs/{id}/state',         'api_handle_bulk_jobs_state', ApiScopes::BULK_READ);
$router->map('GET',   '/api/v1/contacts',                    'api_handle_contacts_list', ApiScopes::CONTACTS_READ);
$router->map('POST',  '/api/v1/contacts',                    'api_handle_contacts_create', ApiScopes::CONTACTS_WRITE);
$router->map('GET',   '/api/v1/contacts/{id}',                'api_handle_contacts_get', ApiScopes::CONTACTS_READ);
$router->map('PATCH', '/api/v1/contacts/{id}',                'api_handle_contacts_update', ApiScopes::CONTACTS_WRITE);
$router->map('DELETE','/api/v1/contacts/{id}',                'api_handle_contacts_delete', ApiScopes::CONTACTS_WRITE);
$router->map('GET',   '/api/v1/balance',                     'api_handle_balance', ApiScopes::BALANCE_READ);
$router->map('GET',   '/api/v1/webhooks',                    'api_handle_webhooks_list', ApiScopes::WEBHOOKS_READ);
$router->map('POST',  '/api/v1/webhooks',                    'api_handle_webhooks_create', ApiScopes::WEBHOOKS_WRITE);
$router->map('GET',   '/api/v1/webhooks/{id}',                'api_handle_webhooks_get', ApiScopes::WEBHOOKS_READ);
$router->map('PATCH', '/api/v1/webhooks/{id}',                'api_handle_webhooks_update', ApiScopes::WEBHOOKS_WRITE);
$router->map('DELETE','/api/v1/webhooks/{id}',                'api_handle_webhooks_delete', ApiScopes::WEBHOOKS_WRITE);
$router->map('POST',  '/api/v1/webhooks/{id}/rotate-secret',  'api_handle_webhooks_rotate_secret', ApiScopes::WEBHOOKS_WRITE);
$router->map('POST',  '/api/v1/webhooks/{id}/test',           'api_handle_webhooks_test', ApiScopes::WEBHOOKS_WRITE);
// Voice messages through ZarinCall (app/Api/Handlers/Voice.php).
$router->map('GET',   '/api/v1/voice/files',                 'api_handle_voice_files_list', ApiScopes::VOICE_READ);
$router->map('POST',  '/api/v1/voice/tts',                   'api_handle_voice_tts', ApiScopes::VOICE_SEND);
$router->map('POST',  '/api/v1/voice/messages',              'api_handle_voice_messages_send', ApiScopes::VOICE_SEND);
$router->map('GET',   '/api/v1/voice/messages/{id}',         'api_handle_voice_messages_get', ApiScopes::VOICE_READ);
$router->map('POST',  '/api/v1/voice/messages/{id}/cancel',  'api_handle_voice_messages_cancel', ApiScopes::VOICE_SEND);
$router->map('POST',  '/api/v1/voice/otp',                   'api_handle_voice_otp', ApiScopes::VOICE_SEND);
// Shared OTP: approved templates sent from the platform's shared lines (app/Api/Handlers/SharedOtp.php).
// /otp/templates is declared before /otp/{id} so the literal path wins.
$router->map('POST',  '/api/v1/otp',                         'api_handle_shared_otp_send', ApiScopes::OTP_SEND);
$router->map('GET',   '/api/v1/otp/templates',               'api_handle_shared_otp_templates', ApiScopes::OTP_SEND);
$router->map('GET',   '/api/v1/otp/{id}',                    'api_handle_shared_otp_get', ApiScopes::OTP_SEND);
$router->map('GET',   '/api/v1/otp/{id}/state',              'api_handle_shared_otp_state', ApiScopes::OTP_SEND);
$router->map('POST',  '/api/v1/otp/{id}/state',              'api_handle_shared_otp_state', ApiScopes::OTP_SEND);
// Shared sending service: recipient + text, the platform picks the line (app/Api/Handlers/SharedService.php).
$router->map('POST',  '/api/v1/shared/messages',             'api_handle_shared_service_send', ApiScopes::SHARED_SEND);
$router->map('GET',   '/api/v1/shared/messages/{id}',        'api_handle_shared_service_get', ApiScopes::SHARED_SEND);
// Telegram user-account service (app/Api/Handlers/Telegram.php, docs/telegram-user-service.md).
$router->map('POST',  '/api/v1/bale/messages',                'api_handle_bale_messages_send', ApiScopes::BALE_SEND);
$router->map('POST',  '/api/v1/bale/otp',                     'api_handle_bale_otp_send', ApiScopes::BALE_SEND);
$router->map('GET',   '/api/v1/bale/messages/{id}',           'api_handle_bale_get', ApiScopes::BALE_READ);

$router->map('GET',   '/api/v1/telegram/accounts',            'api_handle_telegram_accounts', ApiScopes::TELEGRAM_READ);
$router->map('POST',  '/api/v1/telegram/messages',            'api_handle_telegram_send', ApiScopes::TELEGRAM_SEND);
$router->map('GET',   '/api/v1/telegram/tariff',              'api_handle_telegram_tariff', ApiScopes::TELEGRAM_READ);
$router->map('GET',   '/api/v1/telegram/report',              'api_handle_telegram_report', ApiScopes::TELEGRAM_READ);
$router->map('GET',   '/api/v1/telegram/messages',            'api_handle_telegram_messages_list', ApiScopes::TELEGRAM_READ);
$router->map('GET',   '/api/v1/telegram/messages/{id}',       'api_handle_telegram_message_get', ApiScopes::TELEGRAM_READ);
$router->map('POST',  '/api/v1/telegram/lookups',             'api_handle_telegram_lookup_create', ApiScopes::TELEGRAM_SEND);
$router->map('GET',   '/api/v1/telegram/lookups/{id}',        'api_handle_telegram_lookup_get', ApiScopes::TELEGRAM_READ);
// WhatsApp service (app/Api/Handlers/WhatsApp.php, docs/whatsapp-service.md).
$router->map('GET',   '/api/v1/whatsapp/accounts',            'api_handle_whatsapp_accounts', ApiScopes::WHATSAPP_READ);
$router->map('POST',  '/api/v1/whatsapp/messages',            'api_handle_whatsapp_send', ApiScopes::WHATSAPP_SEND);
$router->map('GET',   '/api/v1/whatsapp/messages/{id}',       'api_handle_whatsapp_message_get', ApiScopes::WHATSAPP_READ);
// Aimed bulk «ارسال با کد پستی» from the platform's number bank (app/Api/Handlers/AimedBulk.php, docs/aimed-bulk.md).
$router->map('GET',   '/api/v1/aimed/provinces',                'api_handle_aimed_provinces', ApiScopes::AIMED_READ);
$router->map('GET',   '/api/v1/aimed/provinces/{code}/cities',  'api_handle_aimed_cities', ApiScopes::AIMED_READ);
$router->map('POST',  '/api/v1/aimed/count',                    'api_handle_aimed_count', ApiScopes::AIMED_READ);
$router->map('POST',  '/api/v1/aimed/requests',                 'api_handle_aimed_requests_create', ApiScopes::AIMED_SEND);
$router->map('GET',   '/api/v1/aimed/requests/{id}',            'api_handle_aimed_requests_get', ApiScopes::AIMED_READ);
$router->map('POST',  '/api/v1/aimed/requests/{id}/confirm',    'api_handle_aimed_requests_confirm', ApiScopes::AIMED_SEND);
$router->map('POST',  '/api/v1/aimed/requests/{id}/cancel',     'api_handle_aimed_requests_cancel', ApiScopes::AIMED_SEND);
// WebEngage SMS service provider endpoint (app/Api/Handlers/WebEngage.php, docs/webengage.md).
$router->map('POST',  WEBENGAGE_API_PATH,                    'api_handle_webengage_sms', ApiScopes::MESSAGES_SEND);

$route = $router->dispatch($method, $path);
if (!$route['matched']) {
    // STEP 5's status-code table has no entry for 405 — both "unknown path" and "known path, wrong
    // method" collapse to the same 404 not_found here, deliberately (also avoids confirming to a
    // caller that a path exists but their method choice was wrong).
    // Issue #14 final audit: 'route' is the fixed literal 'unmatched', never the raw request path
    // (which could carry an arbitrary/attacker-supplied string) -- bounded cardinality preserved.
    Metrics::increment('api.request', 1, ['route' => 'unmatched', 'method' => $metricMethod, 'status' => '404']);
    api_request_metric_record('unmatched', $metricMethod, '4xx', (microtime(true) - $startedAt) * 1000);
    ApiResponse::error(404, ApiResponse::CODE_NOT_FOUND, 'Route not found.');
    exit;
}

// Registered once the route is known, so EVERY exit from here on (rate limit, auth, allowlist,
// scope, subscription/feature gates, body-parse error, the handler itself, or the uncaught-exception
// branch) is counted exactly once, regardless of which `exit` statement actually runs -- rather
// than hand-instrumenting each of those branches individually and risking one being missed.
$metricRoute = is_string($route['handler']) ? $route['handler'] : 'closure';
// The delivery state routes are polled far more than anything else (docs/public-api.md «Speed»): one
// round trip per query instead of two, and their counters go through a buffer.
$isStateRoute = in_array($route['handler'], API_DELIVERY_STATE_HANDLERS, true);
if ($isStateRoute) db()->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
$principal = null;
register_shutdown_function(static function () use ($metricRoute, $metricMethod, $startedAt, $isStateRoute, &$principal): void {
    $statusCode = http_response_code();
    $statusBucket = is_int($statusCode) ? ((int)($statusCode / 100) . 'xx') : 'unknown';
    $durationMs = (microtime(true) - $startedAt) * 1000;
    Metrics::increment('api.request', 1, ['route' => $metricRoute, 'method' => $metricMethod, 'status' => $statusBucket]);
    Metrics::timing('api.request.duration', $durationMs, ['route' => $metricRoute]);
    if ($isStateRoute) {
        state_meter_record($metricRoute, isset($principal['organization_id']) ? (int)$principal['organization_id'] : null, (int)$statusCode, $durationMs);
        $label = "{$metricRoute}|{$metricMethod}|{$statusBucket}";
        api_counters_add(['requests' => [$label => 1], 'duration_ms' => [$label => (int)round($durationMs)]]);
    } else {
        api_request_metric_record($metricRoute, $metricMethod, $statusBucket, $durationMs);
    }
});

// Basic auth (API key as the password) only where the caller cannot send a Bearer token.
$principal = ApiAuth::authenticate($isWebEngage);
require_once __DIR__ . '/../../app/Observability/ApiMonitor.php';
if ($principal !== null) api_monitor_emit_principal($principal);
$authFailureCategory = $principal === null ? (ApiAuth::authorizationHeader() === null ? 'no_credentials' : 'invalid_credentials') : null;

$rateLimit = api_rate_limit_check($principal, $isStateRoute);
if (!$rateLimit['ok']) {
    header('Retry-After: ' . $rateLimit['retry_after']);
    Logger::warning('api.rate_limited', ['path' => $path, 'method' => $method, 'api_key_id' => $principal['api_key_id'] ?? null]);
    ApiResponse::error(429, ApiResponse::CODE_RATE_LIMITED, 'Too many requests — slow down and retry after the indicated delay.');
    exit;
}

if ($principal === null) {
    Logger::warning('api.auth_failed', ['path' => $path, 'method' => $method, 'category' => $authFailureCategory]);
    ApiResponse::error(401, ApiResponse::CODE_UNAUTHENTICATED, 'Missing or invalid API credentials.');
    exit;
}

// Issue #24 — organization allowlist is deliberately evaluated only AFTER authentication. The
// organization cannot be known safely before that point, and rate limiting stays ahead of this
// database check so repeated denied calls remain bounded. client_ip() itself honors X-Forwarded-For
// only when REMOTE_ADDR is a configured TRUSTED_PROXY_IPS peer; arbitrary forwarded headers never
// influence this decision.
$ipAccess = allowed_ip_access_decision((int)$principal['organization_id']);
if (!$ipAccess['allowed']) {
    allowed_ip_record_api_denial($principal, $ipAccess);
    if ($isWebEngage) {
        webengage_reject(WEBENGAGE_CODE_IP_NOT_WHITELISTED, 'Request source IP is not allowed for this organization.');
        exit;
    }
    ApiResponse::error(403, ApiResponse::CODE_FORBIDDEN, 'Request source IP is not allowed for this organization.');
    exit;
}

if ($route['scope'] !== null && !api_key_has_scope($principal, $route['scope'])) {
    Logger::warning('api.scope_denied', ['path' => $path, 'method' => $method, 'api_key_id' => $principal['api_key_id'], 'required_scope' => $route['scope']]);
    ApiResponse::error(403, ApiResponse::CODE_FORBIDDEN, 'This API key does not have the required scope for this action.');
    exit;
}

// Phase 13 (STEP 11/55) — plan enforcement, applied AFTER authentication + scope and BEFORE any
// handler runs. An API scope and a plan entitlement are deliberately never conflated: a key may
// legitimately hold `messages:send` while the organization's plan doesn't include API access at
// all, and both checks must pass independently (Invariant N).
// A key works only as far as its creator's panel menus reach (app/MenuAccess.php): closing «ارسال
// پیامک» for a user also closes sending through the keys that user created.
$menuRefusal = menu_access_api_refusal((int)($principal['created_by_user_id'] ?? 0), $path);
if ($menuRefusal !== null) {
    Logger::warning('api.menu_access_denied', ['path' => $path, 'method' => $method, 'api_key_id' => $principal['api_key_id'], 'menu' => $menuRefusal]);
    ApiResponse::error(403, ApiResponse::CODE_FORBIDDEN, 'This account is not allowed to use this part of the panel.');
    exit;
}

$apiOrganizationId = (int)$principal['organization_id'];
if (!organization_subscription_serviceable($apiOrganizationId)) {
    Logger::warning('api.subscription_inactive', ['path' => $path, 'organization_id' => $apiOrganizationId, 'api_key_id' => $principal['api_key_id']]);
    Metrics::increment('billing.api.blocked', 1, ['reason' => 'subscription_inactive']);
    ApiResponse::error(402, ApiResponse::CODE_SUBSCRIPTION_INACTIVE, 'This organization\'s subscription is not active.');
    exit;
}
if (!organization_has_entitlement($apiOrganizationId, Entitlements::PUBLIC_API)) {
    Logger::warning('api.entitlement_denied', ['path' => $path, 'organization_id' => $apiOrganizationId, 'entitlement' => Entitlements::PUBLIC_API]);
    Metrics::increment('billing.api.blocked', 1, ['reason' => 'feature_not_available']);
    ApiResponse::error(403, ApiResponse::CODE_FEATURE_NOT_AVAILABLE, 'The public API is not included in this organization\'s current plan.');
    exit;
}
// Webhook routes additionally require the webhooks entitlement — a plan can include API access
// without including webhooks.
if (str_starts_with($path, '/api/v1/webhooks') && !organization_has_entitlement($apiOrganizationId, Entitlements::WEBHOOKS)) {
    Metrics::increment('billing.api.blocked', 1, ['reason' => 'webhooks_not_available']);
    ApiResponse::error(403, ApiResponse::CODE_FEATURE_NOT_AVAILABLE, 'Webhooks are not included in this organization\'s current plan.');
    exit;
}

// A POST to a delivery state route is a read: it may come without a body, so it is not held to the
// Content-Type rule of the write endpoints (a JSON body, when sent, is still parsed).
$requiresJsonBody = in_array($method, ['POST', 'PATCH', 'PUT'], true)
    && !in_array($route['handler'], API_DELIVERY_STATE_HANDLERS, true);
$bodyResult = ApiRequest::jsonBody($requiresJsonBody);
if (!$bodyResult['ok']) {
    ApiResponse::error($bodyResult['status'], $bodyResult['code'], $bodyResult['message']);
    exit;
}

$ctx = [
    'principal' => $principal,
    'params'    => $route['params'],
    'query'     => $_GET,
    'body'      => $bodyResult['data'],
    'raw'       => $bodyResult['raw'],
];

if ($isStateRoute) ob_start();
try {
    ($route['handler'])($ctx);
} catch (Throwable $t) {
    // Invariant H: never let a raw exception message/stack trace/SQL fragment reach the client —
    // the full detail still goes to Logger for internal investigation, same split as
    // app/Support/ErrorHandler.php uses for the HTML side of this app.
    Logger::critical('api.handler_exception', ['path' => $path, 'method' => $method, 'exception' => $t]);
    if (!headers_sent()) {
        ApiResponse::error(500, ApiResponse::CODE_INTERNAL_ERROR, 'An unexpected error occurred. Reference the request id if you contact support.');
    }
}

// A polled answer goes out before the audit record and the counters are written: with its length known,
// the client has it complete and does not wait for them.
if ($isStateRoute) {
    if (!headers_sent()) header('Content-Length: ' . ob_get_length());
    ob_end_flush();
    flush();
}

// Metric recording for this request happens in the register_shutdown_function() registered right
// after the route was matched above -- it fires exactly once regardless of which exit path (this
// success path, or any of the earlier gate failures) actually ran.

Logger::info('api.request.completed', [
    'method'          => $method,
    'path'            => $path,
    'status'          => http_response_code(),
    'api_key_id'      => $principal['api_key_id'],
    'key_prefix'      => $principal['key_prefix'],
    'organization_id' => $principal['organization_id'],
    'duration_ms'     => (int)((microtime(true) - $startedAt) * 1000),
]);
