<?php
/**
 * ELLSMS — the mobile API's handlers (/api/mobile/v1/*, public/api/mobile.php, docs/mobile-app.md).
 *
 * Every handler runs as the signed-in user, through the same helpers the panel pages use, under the
 * same rules: menus closed for the user answer 403, organization permissions are checked as in the
 * pages, and every number, message and amount is scoped exactly as on the panel. Responses use the
 * public API's envelope (app/Api/Response.php): {"data": …, "meta": …} or {"error": {code, message}},
 * with error messages in Persian, ready to show.
 *
 * A handler is fn(array $ctx, array $params): void — $ctx = ['me' => user, 'token' => token row|null,
 * 'body' => decoded JSON body]; $params are the route's {placeholders}.
 */

declare(strict_types=1);

require_once __DIR__ . '/MobileApp.php';
require_once __DIR__ . '/TotpMfa.php';
require_once __DIR__ . '/tickets.php';
require_once __DIR__ . '/Dashboard.php';
require_once __DIR__ . '/FinancialLog.php';
require_once __DIR__ . '/Reports/SentMessages.php';
require_once __DIR__ . '/Reports/ReceivedMessages.php';

/* ==========================================================================
   Small helpers
   ========================================================================== */

final class MobileApiError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}

function mobile_fail(int $status, string $code, string $message, array $fields = []): never {
    throw new MobileApiError($status, $code, $message, $fields);
}

function mobile_ok(array $data, array $meta = [], int $status = 200): void {
    ApiResponse::success($status, $data, $meta);
}

function mobile_str(array $body, string $key, int $max = 5000): string {
    $v = $body[$key] ?? '';
    return is_scalar($v) ? mb_substr(trim((string)$v), 0, $max) : '';
}

/** Pure: a Gregorian 'Y-m-d' from the app, or null. */
function mobile_date(mixed $raw): ?string {
    $v = from_persian_digits(trim((string)($raw ?? '')));
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    return $v;
}

/** Pure: adds the jalali y/m/d query keys sent_report_filters() / received_report_filters() read. */
function mobile_report_query(array $get): array {
    $query = $get;
    foreach (['from', 'to'] as $name) {
        $date = mobile_date($get[$name] ?? null);
        unset($query[$name]);
        if ($date === null) continue;
        [$jy, $jm, $jd] = gregorian_to_jalali((int)substr($date, 0, 4), (int)substr($date, 5, 2), (int)substr($date, 8, 2));
        $query["{$name}_y"] = $jy;
        $query["{$name}_m"] = $jm;
        $query["{$name}_d"] = $jd;
    }
    return $query;
}

/** UTC 'Y-m-d H:i:s' -> ISO 8601 (Z). */
function mobile_iso_utc(?string $utc): ?string {
    if ($utc === null || trim($utc) === '') return null;
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    } catch (Throwable) {
        return null;
    }
}

/** Tehran-local 'Y-m-d H:i:s' -> ISO 8601 with offset. */
function mobile_iso_local(?string $local): ?string {
    if ($local === null || trim($local) === '') return null;
    try {
        return (new DateTimeImmutable($local, new DateTimeZone('Asia/Tehran')))->format(DATE_ATOM);
    } catch (Throwable) {
        return null;
    }
}

function mobile_is_admin(array $me): bool {
    return ($me['role'] ?? '') === 'admin';
}

/** 403 unless the user's menus include one of $keys (platform admins always pass). */
function mobile_require_menu(array $me, string ...$keys): void {
    if (mobile_is_admin($me)) return;
    foreach ($keys as $key) {
        if (menu_access_allows($me, $key)) return;
    }
    mobile_fail(403, ApiResponse::CODE_FORBIDDEN, 'این بخش برای حساب شما باز نیست.');
}

/**
 * 403 unless the organization has passed the KYC gate (app/Kyc.php) — the same gates
 * app/Support/KycGateMiddleware.php applies to the panel's send pages. Admins always pass.
 */
function mobile_require_kyc(array $me, string $gate): void {
    if (mobile_is_admin($me)) return;
    $organizationId = (int)($me['organization_id'] ?? 0);
    if ($organizationId <= 0 || kyc_feature_allowed($organizationId, $gate)) return;
    Logger::warning('kyc.feature_blocked', ['organization_id' => $organizationId, 'user_id' => (int)$me['id'], 'gate' => $gate, 'script' => 'mobile']);
    mobile_fail(403, ApiResponse::CODE_FORBIDDEN, kyc_gate_denial_message($organizationId, $gate) . ' ابتدا مراحل احراز هویت را در پنل («شروع کار») تکمیل کنید.');
}

/** The organization membership, after checking $permission (403 otherwise). Admins: null. */
function mobile_require_permission(array $me, string $permission): ?array {
    if (mobile_is_admin($me)) return null;
    $org = current_organization();
    if (!$org || !membership_has_permission($org, $permission)) {
        mobile_fail(403, ApiResponse::CODE_FORBIDDEN, 'شما اجازه‌ی انجام این عملیات را ندارید.');
    }
    return $org;
}

function mobile_require_admin(array $me): void {
    if (!mobile_is_admin($me)) {
        mobile_fail(403, ApiResponse::CODE_FORBIDDEN, 'این بخش فقط برای مدیران است.');
    }
}

/* ==========================================================================
   Public: server info and sign-in
   ========================================================================== */

function mobile_handle_info(array $ctx, array $params): void {
    $brand = current_brand();
    mobile_ok([
        'name' => (string)$brand['name'],
        'support_phone' => (string)($brand['support_phone'] ?? ''),
        'version' => app_version(),
        'environment' => app_env(),
        'registration_open' => setting('registration_mode', 'approval') !== 'closed',
        'register_url' => '/register',
        'api' => 'mobile/v1',
    ]);
}

function mobile_login_payload(array $issued, int $userId): array {
    $_SESSION['uid'] = $userId;
    session_bind_password_version($userId);
    $me = current_user();
    if ($me && ($org = current_organization())) $me['organization_id'] = (int)$org['organization_id'];
    return [
        'status' => 'ok',
        'token' => $issued['token'],
        'expires_at' => mobile_iso_local($issued['expires_at']),
        'user' => $me ? mobile_user_payload($me) : null,
    ];
}

function mobile_handle_login(array $ctx, array $params): void {
    $body = $ctx['body'];
    $username = mobile_str($body, 'username', 190);
    $password = is_string($body['password'] ?? null) ? (string)$body['password'] : '';
    $device = mobile_str($body, 'device_name', 120);
    $platform = mobile_str($body, 'platform', 20) ?: 'android';
    $version = mobile_str($body, 'app_version', 40);
    if ($username === '' || $password === '') {
        mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'نام کاربری و رمز عبور را وارد کنید.');
    }

    $max = rate_limit_config('RATE_LIMIT_LOGIN_MAX', 10);
    $window = rate_limit_config('RATE_LIMIT_LOGIN_WINDOW_SECONDS', 900);
    $ipOk = rate_limit_hit(rate_limit_bucket('login', 'ip', client_ip()), $max, $window);
    $userOk = rate_limit_hit(rate_limit_bucket('login', 'username', mb_strtolower($username)), $max, $window);
    if (!$ipOk || !$userOk) {
        Logger::warning('mobile.login.rate_limited', ['ip' => client_ip()]);
        mobile_fail(429, ApiResponse::CODE_RATE_LIMITED, 'تعداد تلاش‌های ورود بیش از حد مجاز بود. لطفاً چند دقیقه دیگر دوباره تلاش کنید.');
    }

    $u = backend_find_user_for_login($username);
    if (!$u || !$u['active'] || $u['deleted'] || !backend_verify_password_and_upgrade((int)$u['id'], $password, $u['password'])) {
        usleep(400000);
        Logger::warning('mobile.login.failed', ['username' => $username]);
        mobile_fail(401, ApiResponse::CODE_UNAUTHENTICATED, 'نام کاربری یا رمز عبور اشتباه است، یا حساب غیرفعال شده است.');
    }
    if (($refusal = mobile_login_refusal($u)) !== null) {
        mobile_fail(403, ApiResponse::CODE_FORBIDDEN, $refusal);
    }

    $userId = (int)$u['id'];
    $methods = mobile_mfa_methods($userId);
    if (!$methods['sms'] && !$methods['totp']) {
        mobile_ok(mobile_login_payload(mobile_token_issue($userId, $device, $platform, $version), $userId));
        return;
    }

    $method = $methods['sms'] && $methods['totp'] ? 'choose' : ($methods['totp'] ? 'totp' : 'sms');
    $challenge = mobile_challenge_create($userId, $method, $device, $platform, $version);
    $info = '';
    if ($method === 'sms') {
        $row = mobile_challenge_find($challenge);
        $info = mobile_send_sms_challenge($row, $u);
    }
    mobile_ok([
        'status' => 'mfa_required',
        'challenge' => $challenge,
        'method' => $method,
        'methods' => array_keys(array_filter($methods)),
        'mobile_hint' => mobile_mask_mobile((string)$u['mobile']),
        'message' => $info,
    ]);
}

/** Sends (or resends) the SMS code for a challenge. Returns a message for the app; fails on errors. */
function mobile_send_sms_challenge(?array $challenge, ?array $u = null): string {
    if (!$challenge) mobile_fail(401, ApiResponse::CODE_UNAUTHENTICATED, 'مهلت ورود تمام شد؛ دوباره وارد شوید.');
    $userId = (int)$challenge['user_id'];
    $u ??= backend_find_user_by_id($userId);
    if (!$u) mobile_fail(401, ApiResponse::CODE_UNAUTHENTICATED, 'مهلت ورود تمام شد؛ دوباره وارد شوید.');
    if ($challenge['sms_sent_at'] !== null && time() - (int)strtotime((string)$challenge['sms_sent_at']) < TWOFA_RESEND_COOLDOWN) {
        mobile_fail(429, ApiResponse::CODE_RATE_LIMITED, 'کمی صبر کنید و دوباره تلاش کنید.');
    }
    $resendOk = rate_limit_hit(
        rate_limit_bucket('2fa_resend', 'user', (string)$userId),
        rate_limit_config('RATE_LIMIT_2FA_RESEND_MAX', 5),
        rate_limit_config('RATE_LIMIT_2FA_RESEND_WINDOW_SECONDS', 3600)
    );
    if (!$resendOk) {
        mobile_fail(429, ApiResponse::CODE_RATE_LIMITED, 'تعداد درخواست‌های پیامک بیش از حد مجاز بود. کمی بعد دوباره تلاش کنید.');
    }
    [$ok, $info] = send_2fa_code($userId, (string)$u['mobile']);
    if (!$ok) {
        mobile_fail(502, ApiResponse::CODE_SERVICE_UNAVAILABLE, 'ارسال کد تأیید ممکن نشد: ' . $info);
    }
    mobile_challenge_update((int)$challenge['id'], ['method' => 'sms', 'sms_sent_at' => date('Y-m-d H:i:s')]);
    return 'کد ورود به شماره‌ی ' . mobile_mask_mobile((string)$u['mobile']) . ' پیامک شد.';
}

function mobile_handle_mfa_send(array $ctx, array $params): void {
    $challenge = mobile_challenge_find(mobile_str($ctx['body'], 'challenge', 64));
    if ($challenge && !mobile_mfa_methods((int)$challenge['user_id'])['sms']) {
        mobile_fail(422, ApiResponse::CODE_INVALID_REQUEST, 'ورود دومرحله‌ای پیامکی برای این حساب فعال نیست.');
    }
    mobile_ok(['status' => 'sent', 'message' => mobile_send_sms_challenge($challenge)]);
}

function mobile_handle_mfa_verify(array $ctx, array $params): void {
    $body = $ctx['body'];
    $challenge = mobile_challenge_find(mobile_str($body, 'challenge', 64));
    if (!$challenge) mobile_fail(401, ApiResponse::CODE_UNAUTHENTICATED, 'مهلت ورود تمام شد؛ دوباره وارد شوید.');
    $userId = (int)$challenge['user_id'];
    $methods = mobile_mfa_methods($userId);
    $method = mobile_str($body, 'method', 10) ?: (string)$challenge['method'];
    if (!in_array($method, ['sms', 'totp'], true) || !$methods[$method]) {
        mobile_fail(422, ApiResponse::CODE_INVALID_REQUEST, 'روش ورود دومرحله‌ای را انتخاب کنید.');
    }
    $code = preg_replace('/\D/', '', from_persian_digits(mobile_str($body, 'code', 20))) ?? '';
    if ($code === '') mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'کد تأیید را وارد کنید.');

    $verifyOk = rate_limit_hit(
        rate_limit_bucket($method === 'totp' ? 'totp_verify' : '2fa_verify', 'user', (string)$userId),
        rate_limit_config('RATE_LIMIT_2FA_VERIFY_MAX', 10),
        rate_limit_config('RATE_LIMIT_2FA_VERIFY_WINDOW_SECONDS', 900)
    );
    if (!$verifyOk) mobile_fail(429, ApiResponse::CODE_RATE_LIMITED, 'تعداد تلاش‌ها بیش از حد مجاز بود. چند دقیقه دیگر دوباره تلاش کنید.');
    mobile_challenge_update((int)$challenge['id'], ['attempts' => (int)$challenge['attempts'] + 1]);

    $valid = $method === 'totp' ? totp_verify_user($userId, $code) : verify_2fa_code($userId, $code);
    if (!$valid) {
        Logger::warning('mobile.mfa.failed', ['user_id' => $userId, 'method' => $method]);
        mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'کد تأیید اشتباه یا منقضی است.');
    }
    $u = backend_find_user_by_id($userId);
    if (!$u || !$u['active'] || $u['deleted'] || ($refusal = mobile_login_refusal($u)) !== null) {
        mobile_fail(403, ApiResponse::CODE_FORBIDDEN, $refusal ?? 'حساب غیرفعال شده است.');
    }
    mobile_challenge_update((int)$challenge['id'], ['used_at' => date('Y-m-d H:i:s')]);
    $issued = mobile_token_issue($userId, (string)$challenge['device_name'], (string)$challenge['platform'], (string)$challenge['app_version']);
    mobile_ok(mobile_login_payload($issued, $userId));
}

function mobile_handle_logout(array $ctx, array $params): void {
    mobile_token_revoke_row((int)$ctx['token']['id'], 'logout');
    audit((int)$ctx['me']['id'], 'mobile.logout', 'device #' . (int)$ctx['token']['id']);
    mobile_ok(['status' => 'signed_out']);
}

/* ==========================================================================
   The account
   ========================================================================== */

/** The features the app turns on for this user (native screens), from the same menu rules as the panel. */
function mobile_features(array $me): array {
    $admin = mobile_is_admin($me);
    $org = current_organization();
    $has = static fn(string ...$keys): bool => $admin || array_reduce($keys, static fn(bool $c, string $k): bool => $c || menu_access_allows($me, $k), false);
    $perm = static fn(string $p): bool => $admin || ($org !== null && membership_has_permission($org, $p));
    return [
        'send' => $has('new_send', 'send') && $perm(Permissions::MESSAGES_SEND),
        'schedule' => $has('new_send', 'send') && $perm(Permissions::SCHEDULES_MANAGE),
        'schedules' => $has('schedules') && $perm(Permissions::SCHEDULES_VIEW),
        'sent' => $has('reports') && $perm(Permissions::REPORTS_VIEW),
        'inbox' => $has('inbox'),
        'contacts' => $has('contacts') && $perm(Permissions::CONTACTS_VIEW),
        'contacts_manage' => $has('contacts') && $perm(Permissions::CONTACTS_MANAGE),
        'tickets' => $has('tickets'),
        'wallet' => $has('financial_log'),
        'buy_credit' => !$admin && menu_access_allows($me, 'buy_credit'),
        'admin' => $admin,
        'delivery_status' => delivery_status_visible($me),
    ];
}

function mobile_user_payload(array $me): array {
    $balance = wallet_balance((int)$me['id']);
    $org = current_organization();
    $account = mobile_is_admin($me) ? null : customer_account((int)$me['id']);
    return [
        'id' => (int)$me['id'],
        'username' => (string)$me['username'],
        'full_name' => (string)($me['full_name'] ?: $me['username']),
        'first_name' => (string)($me['first_name'] ?? ''),
        'last_name' => (string)($me['last_name'] ?? ''),
        'email' => (string)($me['email'] ?? ''),
        'mobile' => (string)($me['mobile'] ?? ''),
        'role' => (string)$me['role'],
        'is_admin' => mobile_is_admin($me),
        'customer_type' => $account['customer_type'] ?? null,
        'organization' => $org ? ['id' => (int)$org['organization_id'], 'name' => (string)($org['organization_name'] ?? $org['name'] ?? ''), 'role' => (string)($org['role'] ?? '')] : null,
        'balance' => [
            'available' => $balance['available'],
            'reserved' => $balance['reserved'],
            'total' => $balance['total'],
            'currency' => 'ریال',
            'level' => profile_credit_level_for((int)$me['credit'], $org ? (int)$org['organization_id'] : 0),
        ],
        'unread_notifications' => notification_unread_count((int)$me['id']),
        'twofa' => ['sms' => !empty($me['twofa_enabled']), 'totp' => totp_enabled((int)$me['id'])],
        'features' => mobile_features($me),
    ];
}

function mobile_handle_me(array $ctx, array $params): void {
    mobile_ok(mobile_user_payload($ctx['me']));
}

function mobile_handle_menu(array $ctx, array $params): void {
    mobile_ok(['groups' => mobile_menu($ctx['me'])]);
}

function mobile_handle_web_session(array $ctx, array $params): void {
    $target = mobile_safe_target(mobile_str($ctx['body'], 'path', 500) ?: '/dashboard');
    $code = mobile_web_code_issue((int)$ctx['token']['id'], (int)$ctx['me']['id'], $target);
    mobile_ok(['url' => '/mobile/sso?code=' . $code, 'expires_in' => MOBILE_WEB_CODE_TTL_SECONDS]);
}

function mobile_handle_devices(array $ctx, array $params): void {
    $current = (int)$ctx['token']['id'];
    $rows = array_map(static fn(array $r): array => [
        'id' => (int)$r['id'],
        'device_name' => (string)$r['device_name'] ?: 'دستگاه بدون نام',
        'platform' => (string)$r['platform'],
        'app_version' => (string)$r['app_version'],
        'created_at' => jdate((string)$r['created_at']),
        'last_used_at' => jdate((string)$r['last_used_at']),
        'last_ip' => (string)$r['last_ip'],
        'current' => (int)$r['id'] === $current,
    ], mobile_tokens_for_user((int)$ctx['me']['id']));
    mobile_ok(['devices' => $rows]);
}

function mobile_handle_device_revoke(array $ctx, array $params): void {
    if (!mobile_token_revoke_for_user((int)$ctx['me']['id'], (int)$params['id'])) {
        mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این دستگاه پیدا نشد.');
    }
    mobile_ok(['status' => 'revoked']);
}

/* ==========================================================================
   Dashboard
   ========================================================================== */

function mobile_status_payload(array $canonical): array {
    return ['status' => (string)$canonical['status'], 'label' => (string)$canonical['label'], 'class' => (string)$canonical['class']];
}

function mobile_handle_dashboard(array $ctx, array $params): void {
    $me = $ctx['me'];
    $scope = dashboard_scope_user_ids($me);
    $today = dashboard_today_counts($scope);
    $yesterday = dashboard_yesterday_counts_so_far($scope);
    // The chart's range: the last 7 days (default) or the last 30, as the app asks with ?days=30.
    $span = (int)($_GET['days'] ?? 7) === 30 ? 30 : 7;
    $days = [];
    foreach (dashboard_daily_breakdown($scope, $span, true) as $date => $c) {
        [$jy, $jm, $jd] = gregorian_to_jalali((int)substr($date, 0, 4), (int)substr($date, 5, 2), (int)substr($date, 8, 2));
        $weekday = JALALI_WEEKDAYS[((int)(new DateTimeImmutable($date))->format('w') + 1) % 7] ?? '';
        $days[] = ['date' => $date, 'label' => to_persian_digits(sprintf('%d/%d', $jm, $jd)), 'weekday' => $weekday] + $c;
    }
    $recent = array_map(static fn(array $r): array => [
        'source' => $r['source'],
        'destination' => $r['destination'],
        'content' => mb_strimwidth((string)$r['content'], 0, 160, '…'),
        'status' => mobile_status_payload($r['status']),
        'at' => mobile_iso_utc($r['at']),
        'at_fa' => jdate_from_utc($r['at']),
        'job_id' => $r['job_id'],
        'job_title' => $r['job_title'],
    ], dashboard_recent_messages($scope, 10));
    $jobs = array_map(static fn(array $j): array => [
        'id' => (int)$j['id'],
        'title' => (string)$j['title'],
        'status' => (string)$j['status'],
        'total' => (int)$j['total_rows'],
        'sent' => (int)$j['sent_rows'],
        'failed' => (int)$j['failed_rows'],
        'created_at' => jdate_from_utc((string)$j['created_at']),
    ], dashboard_recent_jobs($scope, 5));
    mobile_ok([
        'today' => $today,
        'yesterday' => $yesterday,
        'change_percent' => dashboard_change_percent((int)$today['total'], (int)$yesterday['total']),
        'delivery_rate' => dashboard_delivery_rate((int)$today['delivered'], (int)$today['sent']),
        'queued' => dashboard_queued_count($scope),
        'days' => $days,
        'recent_messages' => $recent,
        'recent_jobs' => $jobs,
        'delivery_status' => delivery_status_visible($me),
        'balance' => wallet_balance((int)$me['id']),
        'unread_notifications' => notification_unread_count((int)$me['id']),
    ]);
}

/* ==========================================================================
   Sending
   ========================================================================== */

function mobile_handle_lines(array $ctx, array $params): void {
    $me = $ctx['me'];
    $default = user_default_send_originator($me);
    if (mobile_is_admin($me)) {
        $rows = db()->query('SELECT number, label FROM ellsms_numbers ORDER BY number LIMIT 500')->fetchAll();
        $lines = array_map(static fn(array $r): array => ['number' => (string)$r['number'], 'label' => (string)($r['label'] ?? ''), 'shared' => false], $rows);
        if ($default !== '' && !in_array($default, array_column($lines, 'number'), true)) {
            array_unshift($lines, ['number' => $default, 'label' => 'خط پیش‌فرض سامانه', 'shared' => false]);
        }
    } else {
        $lines = [];
        $seen = [];
        foreach (user_sendable_numbers($me) as $r) {
            $n = (string)$r['number'];
            if (isset($seen[$n])) continue;
            $seen[$n] = true;
            $lines[] = ['number' => $n, 'label' => (string)($r['label'] ?? ''), 'shared' => !empty($r['shared'])];
        }
    }
    $myOrgId = $me['organization_id'] ?? null;
    $gr = db()->prepare("SELECT group_name, COUNT(*) c FROM ellsms_contacts WHERE (organization_id = ? OR (organization_id IS NULL AND user_id = ?)) AND group_name<>'' GROUP BY group_name ORDER BY group_name");
    $gr->execute([$myOrgId, $me['id']]);
    mobile_ok([
        'lines' => $lines,
        'default' => $default,
        'groups' => array_map(static fn(array $g): array => ['name' => (string)$g['group_name'], 'count' => (int)$g['c']], $gr->fetchAll()),
        'max_destinations' => 1000,
    ]);
}

/**
 * The send's inputs, assembled like public/send.php: [originator, content, normalized destinations,
 * raw destination tokens].
 */
function mobile_send_inputs(array $me, array $body): array {
    $originator = mobile_str($body, 'originator', 30) ?: user_default_send_originator($me);
    $content = optout_suffix_maybe(sms_text_from_form($body['content'] ?? ''), optout_suffix_for_user((int)$me['id']));
    $rawInput = $body['destinations'] ?? '';
    $rawText = is_array($rawInput) ? implode("\n", array_map(static fn($v): string => is_scalar($v) ? (string)$v : '', $rawInput)) : (string)$rawInput;
    $rawText = from_persian_digits($rawText);
    $dests = parse_destinations($rawText);
    $rawDests = preg_split('/[\s,;،]+/u', $rawText, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $group = mobile_str($body, 'group', 80);
    if ($group !== '') {
        $st = db()->prepare('SELECT mobile FROM ellsms_contacts WHERE (organization_id = ? OR (organization_id IS NULL AND user_id = ?)) AND group_name = ?');
        $st->execute([$me['organization_id'] ?? null, $me['id'], $group]);
        foreach ($st->fetchAll() as $c) {
            $rawDests[] = $c['mobile'];
            if ($n = normalize_msisdn((string)$c['mobile'])) $dests[] = $n;
        }
    }
    return [$originator, $content, array_values(array_unique($dests)), $rawDests];
}

function mobile_handle_send_estimate(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'new_send', 'send');
    mobile_require_permission($me, Permissions::MESSAGES_SEND);
    mobile_require_kyc($me, 'sms_send');
    [$originator, $content, , $rawDests] = mobile_send_inputs($me, $ctx['body']);
    $est = estimate_message_cost($me, $originator, $rawDests, $content);
    if (!$est['ok']) {
        mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, cost_preview_reason_message((string)($est['reason'] ?? '')));
    }
    mobile_ok([
        'originator' => $est['originator'],
        'recipients' => $est['recipients'],
        'segments' => ['per_recipient' => $est['segments']['per_recipient'], 'total' => $est['segments']['total']],
        'characters' => mb_strlen($content, 'UTF-8'),
        'estimated_cost' => (int)$est['pricing']['estimated_cost'],
        'wallet' => $est['wallet'],
        'content' => $content,
    ]);
}

function mobile_handle_send(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'new_send', 'send');
    $org = mobile_require_permission($me, Permissions::MESSAGES_SEND);
    mobile_require_kyc($me, 'sms_send');
    [$originator, $content, $dests] = mobile_send_inputs($me, $ctx['body']);
    if ($content === '') mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'متن پیام خالی است.');
    if (!$dests) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'شماره مقصد معتبری وارد نشده است.');
    if (count($dests) > 1000) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'در هر ارسال از اپلیکیشن حداکثر ۱٬۰۰۰ شماره مجاز است؛ برای ارسال‌های بزرگ‌تر از ارسال از فایل در پنل استفاده کنید.');

    $scheduleAt = mobile_str($ctx['body'], 'schedule_at', 20);
    if ($scheduleAt !== '') {
        $scheduleAt = from_persian_digits($scheduleAt);
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $scheduleAt) || strtotime($scheduleAt) === false) {
            mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'زمان ارسال معتبر نیست.');
        }
        $runAt = $scheduleAt . ':00';
        if ($org !== null && !membership_has_permission($org, Permissions::SCHEDULES_MANAGE)) {
            mobile_fail(403, ApiResponse::CODE_FORBIDDEN, 'شما اجازه‌ی زمان‌بندی ارسال را ندارید.');
        }
        if (!organization_has_entitlement((int)($me['organization_id'] ?? 0), Entitlements::SCHEDULES)) {
            mobile_fail(403, ApiResponse::CODE_FEATURE_NOT_AVAILABLE, 'ارسال زمان‌بندی‌شده در پلن فعلی سازمان شما موجود نیست.');
        }
        if ($runAt <= date('Y-m-d H:i:s')) {
            mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'زمان زمان‌بندی‌شده باید در آینده باشد.');
        }
        $repeat = mobile_str($ctx['body'], 'repeat', 10);
        $repeat = in_array($repeat, ['none', 'daily', 'weekly', 'monthly'], true) ? $repeat : 'none';
        $slot = entitlement_with_resource_slot((int)($me['organization_id'] ?? 0), Limits::ACTIVE_SCHEDULES, static function (PDO $db) use ($me, $originator, $dests, $content, $runAt, $repeat) {
            $db->prepare('INSERT INTO ellsms_schedule (user_id, organization_id, originator, destinations, content, run_at, repeat_type) VALUES (?,?,?,?,?,?,?)')
               ->execute([$me['id'], $me['organization_id'] ?? null, $originator, json_encode($dests), $content, $runAt, $repeat]);
            return true;
        });
        if (!$slot['ok']) {
            mobile_fail(409, ApiResponse::CODE_RESOURCE_LIMIT_REACHED, 'به سقف تعداد زمان‌بندی‌های فعال پلن فعلی رسیده‌اید (' . to_persian_digits((string)$slot['limit']) . ' مورد).');
        }
        audit((int)$me['id'], 'schedule.create', count($dests) . ' dest @ ' . $runAt . ' (mobile)');
        mobile_ok(['status' => 'scheduled', 'message' => 'برای ' . jdate($runAt) . ' زمان‌بندی شد — ' . to_persian_digits((string)count($dests)) . ' شماره.', 'recipients' => count($dests)], [], 201);
        return;
    }

    [$ok, $info] = dispatch_message($me, $originator, $dests, $content);
    audit((int)$me['id'], 'sms.send', count($dests) . ' dest, ok=' . (int)$ok . ' (mobile)');
    if (!$ok) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$info);
    mobile_ok(['status' => 'sent', 'message' => (string)$info, 'recipients' => count($dests)], [], 201);
}

function mobile_handle_schedules(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'schedules');
    mobile_require_permission($me, Permissions::SCHEDULES_VIEW);
    $where = mobile_is_admin($me) ? '1=1' : 's.user_id = ' . (int)$me['id'];
    $rows = db()->query("SELECT s.* FROM ellsms_schedule s WHERE {$where}
                         ORDER BY FIELD(s.status,'active','processing','done','cancelled'), s.run_at DESC LIMIT 200")->fetchAll();
    $names = backend_usernames_by_ids(array_column($rows, 'user_id'));
    $statusFa = ['active' => 'فعال', 'processing' => 'در حال ارسال', 'done' => 'انجام‌شده', 'cancelled' => 'لغوشده'];
    $repeatFa = ['none' => 'یک‌بار', 'daily' => 'روزانه', 'weekly' => 'هفتگی', 'monthly' => 'ماهانه'];
    mobile_ok(['schedules' => array_map(static function (array $s) use ($names, $statusFa, $repeatFa): array {
        $dests = json_decode((string)$s['destinations'], true);
        return [
            'id' => (int)$s['id'],
            'username' => $names[(int)$s['user_id']] ?? '',
            'originator' => (string)$s['originator'],
            'content' => (string)$s['content'],
            'recipients' => is_array($dests) ? count($dests) : 0,
            'run_at' => jdate((string)$s['run_at']),
            'repeat' => $repeatFa[$s['repeat_type'] ?? 'none'] ?? (string)($s['repeat_type'] ?? ''),
            'status' => (string)$s['status'],
            'status_label' => $statusFa[$s['status']] ?? (string)$s['status'],
            'can_cancel' => in_array($s['status'], ['active', 'processing'], true),
        ];
    }, $rows)]);
}

function mobile_handle_schedule_cancel(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'schedules');
    mobile_require_permission($me, Permissions::SCHEDULES_MANAGE);
    $id = (int)$params['id'];
    $sql = "UPDATE ellsms_schedule SET status='cancelled' WHERE id = ? AND status IN ('active','processing')";
    $args = [$id];
    if (!mobile_is_admin($me)) { $sql .= ' AND user_id = ?'; $args[] = (int)$me['id']; }
    $st = db()->prepare($sql);
    $st->execute($args);
    if ($st->rowCount() === 0) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این زمان‌بندی پیدا نشد یا قبلاً تمام شده است.');
    audit((int)$me['id'], 'schedule.cancel', "#{$id} (mobile)");
    mobile_ok(['status' => 'cancelled']);
}

/* ==========================================================================
   Sent and received messages
   ========================================================================== */

function mobile_sent_row(array $r, bool $isAdmin): array {
    return [
        'ref' => (string)$r['ref'],
        'source' => (string)$r['source'],
        'originator' => shared_line_mask((string)($r['originator'] ?? ''), $isAdmin),
        'destination' => (string)$r['destination_display'],
        'username' => (string)$r['username'],
        'operator' => (string)$r['operator_name'],
        'content' => (string)($r['content'] ?? ''),
        'parts' => (int)$r['parts'],
        'type' => (string)$r['type_label'],
        'status' => (string)$r['report_status'],
        'status_label' => (string)$r['status_label'],
        'status_class' => sent_report_status_class((string)$r['report_status']),
        'requested_at' => sent_report_datetime($r['requested_at'] ?? null),
        'delivered_at' => !empty($r['delivered_at']) ? sent_report_datetime($r['delivered_at']) : null,
    ];
}

function mobile_handle_sent(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'reports');
    mobile_require_permission($me, Permissions::REPORTS_VIEW);
    $isAdmin = mobile_is_admin($me);
    sent_report_show_delivery(delivery_status_visible($me));
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
    $query = mobile_report_query($_GET);
    $query['per_page'] = 25;
    $f = sent_report_filters($query, $isAdmin, $today);
    $scope = dashboard_scope_user_ids($me);
    $cursor = (string)($_GET['cursor'] ?? '');
    $result = sent_report_page($f, $scope, !$isAdmin, $cursor !== '' ? $cursor : null);
    $summary = null;
    if ($cursor === '') {
        $summary = sent_report_summary($f, $scope, !$isAdmin, $parts);
        $summary['parts'] = $parts;
    }
    mobile_ok(
        ['messages' => array_map(static fn(array $r): array => mobile_sent_row($r, $isAdmin), $result['rows']), 'summary' => $summary],
        ['next_cursor' => $result['next'], 'from' => $f['from'], 'to' => $f['to'], 'notice' => $f['notice'], 'statuses' => sent_report_statuses()]
    );
}

function mobile_handle_sent_detail(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'reports');
    mobile_require_permission($me, Permissions::REPORTS_VIEW);
    $isAdmin = mobile_is_admin($me);
    sent_report_show_delivery(delivery_status_visible($me));
    $m = sent_report_find((string)$params['ref'], dashboard_scope_user_ids($me), !$isAdmin, $isAdmin);
    if (!$m) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این پیام پیدا نشد.');
    $cost = $m['cost_breakdown'] ?? [];
    mobile_ok(mobile_sent_row($m, $isAdmin) + [
        'characters' => (int)$m['characters'],
        'format' => (string)$m['format'],
        'error' => (string)($m['error_message'] ?? ''),
        'job_title' => (string)($m['job_title'] ?? ''),
        'cost' => is_array($cost) ? ['formula' => sent_report_cost_formula($cost), 'state' => (string)($cost['label'] ?? $cost['state'] ?? '')] : null,
        'gateway' => $m['gateway_name'],
        'route' => $m['route_name'],
    ]);
}

function mobile_handle_received(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'inbox');
    $isAdmin = mobile_is_admin($me);
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
    $query = mobile_report_query($_GET);
    $query['per_page'] = 25;
    $f = received_report_filters($query, $isAdmin, $today);
    $allowed = allowed_originators($me);
    [$W, $p] = received_report_where($f, $allowed);
    $total = backend_inbound_count($W, $p);
    [$page, $offset] = pager_offset($total, 25);
    $rows = received_report_decorate(backend_inbound_rows($W, $p, 25, $offset));
    mobile_ok(['messages' => array_map(static fn(array $m): array => [
        'id' => (int)$m['id'],
        'sender' => (string)$m['originator'],
        'line' => (string)$m['destination'],
        'owner' => (string)$m['owner_name'],
        'operator' => (string)$m['operator_name'],
        'content' => (string)$m['content'],
        'parts' => (int)$m['parts'],
        'received_at' => received_report_datetime((string)$m['received_at']),
        'received_iso' => mobile_iso_local((string)$m['received_at']),
        'forward' => (string)$m['forward_label'],
    ], $rows)], ['page' => $page, 'pages' => pager_pages($total, 25), 'total' => $total, 'from' => $f['from'], 'to' => $f['to'], 'has_lines' => $allowed !== []]);
}

/* ==========================================================================
   Contacts
   ========================================================================== */

function mobile_contact_payload(array $c): array {
    return [
        'id' => (int)$c['id'],
        'name' => trim((string)$c['name'] . ' ' . (string)($c['last_name'] ?? '')),
        'first_name' => (string)$c['name'],
        'last_name' => (string)($c['last_name'] ?? ''),
        'mobile' => (string)$c['mobile'],
        'group' => (string)$c['group_name'],
        'email' => (string)($c['email'] ?? ''),
    ];
}

function mobile_handle_contacts(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'contacts');
    mobile_require_permission($me, Permissions::CONTACTS_VIEW);
    $ownership = '(organization_id = ? OR (organization_id IS NULL AND user_id = ?))';
    $base = [$me['organization_id'] ?? null, $me['id']];
    $where = $ownership;
    $args = $base;
    $group = trim((string)($_GET['group'] ?? ''));
    if ($group !== '') { $where .= ' AND group_name = ?'; $args[] = $group; }
    $q = trim(from_persian_digits((string)($_GET['q'] ?? '')));
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 60)) . '%';
        // Numbers are stored as 98912…; someone typing 0912… means the same digits without the 0.
        $digits = preg_replace('/\D/', '', $q) ?? '';
        $mobileLike = $digits !== '' && preg_match('/^\d+$/', $q) ? '%' . ltrim(preg_replace('/^(\+?98|0098)/', '', $digits) ?? $digits, '0') . '%' : $like;
        $where .= ' AND (name LIKE ? OR mobile LIKE ?)';
        array_push($args, $like, $mobileLike);
    }
    $count = db()->prepare("SELECT COUNT(*) FROM ellsms_contacts WHERE {$where}");
    $count->execute($args);
    $total = (int)$count->fetchColumn();
    [$page, $offset] = pager_offset($total, 50);
    $cols = 'id, name, mobile, group_name' . (contacts_have_detail_columns() ? ', last_name, email' : '');
    $st = db()->prepare("SELECT {$cols} FROM ellsms_contacts WHERE {$where} ORDER BY id DESC LIMIT 50 OFFSET {$offset}");
    $st->execute($args);
    $gr = db()->prepare("SELECT group_name, COUNT(*) c FROM ellsms_contacts WHERE {$ownership} AND group_name<>'' GROUP BY group_name ORDER BY group_name");
    $gr->execute($base);
    mobile_ok([
        'contacts' => array_map('mobile_contact_payload', $st->fetchAll()),
        'groups' => array_map(static fn(array $g): array => ['name' => (string)$g['group_name'], 'count' => (int)$g['c']], $gr->fetchAll()),
    ], ['page' => $page, 'pages' => pager_pages($total, 50), 'total' => $total]);
}

function mobile_handle_contact_create(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'contacts');
    mobile_require_permission($me, Permissions::CONTACTS_MANAGE);
    $body = $ctx['body'];
    $mobile = normalize_msisdn(from_persian_digits(mobile_str($body, 'mobile', 30)));
    if (!$mobile) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'شماره موبایل معتبر نیست.', ['mobile' => ['invalid_format']]);
    $name = mobile_str($body, 'name', 120);
    $group = mobile_str($body, 'group', 80);
    $orgId = isset($me['organization_id']) ? (int)$me['organization_id'] : null;
    $limit = organization_limit((int)$orgId, Limits::CONTACTS);
    if ($limit !== null && entitlement_current_resource_count((int)$orgId, Limits::CONTACTS, db()) >= $limit) {
        mobile_fail(409, ApiResponse::CODE_RESOURCE_LIMIT_REACHED, 'به سقف تعداد مخاطبین پلن فعلی رسیده‌اید.');
    }
    if (!contact_insert(db(), (int)$me['id'], $orgId, $name, $mobile, $group)) {
        mobile_fail(409, ApiResponse::CODE_CONFLICT, 'این شماره از قبل در همین گروه ثبت شده است.');
    }
    $id = contact_find_id(db(), (int)$me['id'], $mobile, $group);
    audit((int)$me['id'], 'contact.add', $mobile . ' (mobile)');
    mobile_ok(['id' => $id, 'name' => $name, 'mobile' => $mobile, 'group' => $group], [], 201);
}

function mobile_handle_contact_update(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'contacts');
    mobile_require_permission($me, Permissions::CONTACTS_MANAGE);
    $body = $ctx['body'];
    $mobile = normalize_msisdn(from_persian_digits(mobile_str($body, 'mobile', 30)));
    if (!$mobile) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'شماره موبایل معتبر نیست.', ['mobile' => ['invalid_format']]);
    try {
        $st = db()->prepare('UPDATE ellsms_contacts SET name = ?, mobile = ?, group_name = ? WHERE id = ? AND (organization_id = ? OR (organization_id IS NULL AND user_id = ?))');
        $st->execute([mobile_str($body, 'name', 120), $mobile, mobile_str($body, 'group', 80), (int)$params['id'], $me['organization_id'] ?? null, $me['id']]);
    } catch (PDOException $e) {
        if (contact_is_duplicate_key($e)) mobile_fail(409, ApiResponse::CODE_CONFLICT, 'این شماره از قبل در همین گروه ثبت شده است.');
        throw $e;
    }
    mobile_ok(['status' => 'updated']);
}

function mobile_handle_contact_delete(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'contacts');
    mobile_require_permission($me, Permissions::CONTACTS_MANAGE);
    $st = db()->prepare('DELETE FROM ellsms_contacts WHERE id = ? AND (organization_id = ? OR (organization_id IS NULL AND user_id = ?))');
    $st->execute([(int)$params['id'], $me['organization_id'] ?? null, $me['id']]);
    if ($st->rowCount() === 0) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این مخاطب پیدا نشد.');
    mobile_ok(['status' => 'deleted']);
}

/* ==========================================================================
   Wallet, notifications, tickets
   ========================================================================== */

function mobile_handle_wallet(array $ctx, array $params): void {
    $me = $ctx['me'];
    $balance = wallet_balance((int)$me['id']);
    $transactions = [];
    $meta = [];
    if (mobile_is_admin($me) || menu_access_allows($me, 'financial_log')) {
        $filters = financial_log_filters($_GET, (int)$me['id']);
        [$where, $args] = financial_log_where($filters);
        $page = pager_page();
        $rows = financial_log_rows($where, $args, 31, ($page - 1) * 30, false);
        $meta = ['page' => $page, 'has_more' => count($rows) > 30];
        foreach (array_slice($rows, 0, 30) as $r) {
            $transactions[] = [
                'id' => (int)$r['id'],
                'type' => financial_log_row_label($r),
                'description' => financial_log_description($r),
                'amount' => (int)$r['amount'],
                'balance_after' => (int)$r['balance_after'],
                'at' => jdate_from_utc((string)$r['created_at']),
            ];
        }
    }
    mobile_ok(['balance' => $balance, 'currency' => 'ریال', 'transactions' => $transactions, 'buy_credit_path' => '/buy-credit.php'], $meta);
}

function mobile_handle_notifications(array $ctx, array $params): void {
    $uid = (int)$ctx['me']['id'];
    $before = max(0, (int)($_GET['before_id'] ?? 0));
    $rows = notification_list($uid, $before, 31);
    $hasMore = count($rows) > 30;
    mobile_ok(['notifications' => array_map(static fn(array $n): array => [
        'id' => (int)$n['id'],
        'event' => (string)$n['event_key'],
        'title' => (string)$n['title'],
        'body' => (string)$n['body'],
        'action_url' => (string)$n['action_url'],
        'severity' => (string)$n['severity'],
        'read' => $n['read_at'] !== null,
        'at' => jdate_from_utc((string)$n['created_at']),
    ], array_slice($rows, 0, 30))], ['has_more' => $hasMore, 'unread' => notification_unread_count($uid)]);
}

function mobile_handle_notification_read(array $ctx, array $params): void {
    notification_mark_read((int)$ctx['me']['id'], (int)$params['id']);
    mobile_ok(['status' => 'read']);
}

function mobile_handle_notifications_read_all(array $ctx, array $params): void {
    notification_mark_all_read((int)$ctx['me']['id']);
    mobile_ok(['status' => 'read']);
}

/**
 * What the app's background check needs in one call: new notifications and new received messages
 * since the ids it last saw (0 = just tell me the latest ids, nothing to show).
 */
function mobile_handle_poll(array $ctx, array $params): void {
    $me = $ctx['me'];
    $uid = (int)$me['id'];
    $sinceNote = max(0, (int)($_GET['notification_id'] ?? 0));
    $notes = [];
    $latestNote = (int)(notification_list($uid, 0, 1)[0]['id'] ?? 0);
    if ($sinceNote > 0 && $latestNote > $sinceNote) {
        $st = db()->prepare('SELECT id, title, body FROM ellsms_notifications WHERE user_id = ? AND id > ? AND read_at IS NULL ORDER BY id DESC LIMIT 5');
        $st->execute([$uid, $sinceNote]);
        $notes = array_map(static fn(array $n): array => ['id' => (int)$n['id'], 'title' => (string)$n['title'], 'body' => (string)$n['body']], $st->fetchAll());
    }
    $inbound = [];
    $latestInbound = 0;
    if (mobile_is_admin($me) ? false : menu_access_allows($me, 'inbox')) {
        $allowed = allowed_originators($me);
        if ($allowed !== [] && inbound_ellsms_store_available()) {
            $ph = implode(',', array_fill(0, count($allowed), '?'));
            $st = db()->prepare("SELECT MAX(id) FROM ellsms_inbound_messages WHERE destination IN ({$ph})");
            $st->execute(array_values($allowed));
            $latestInbound = (int)$st->fetchColumn();
            $sinceIn = max(0, (int)($_GET['inbound_id'] ?? 0));
            if ($sinceIn > 0 && $latestInbound > $sinceIn) {
                $st = db()->prepare("SELECT id, originator, content FROM ellsms_inbound_messages WHERE destination IN ({$ph}) AND id > ? ORDER BY id DESC LIMIT 5");
                $st->execute(array_merge(array_values($allowed), [$sinceIn]));
                $inbound = array_map(static fn(array $m): array => ['id' => (int)$m['id'], 'sender' => (string)$m['originator'], 'content' => mb_strimwidth((string)$m['content'], 0, 200, '…')], $st->fetchAll());
            }
        }
    }
    mobile_ok([
        'notification_id' => $latestNote,
        'inbound_id' => $latestInbound,
        'unread_notifications' => notification_unread_count($uid),
        'notifications' => $notes,
        'inbound' => $inbound,
    ]);
}

function mobile_ticket_access(array $me, int $id): array {
    $ticket = ticket_find($id);
    if (!$ticket || (!mobile_is_admin($me) && (int)$ticket['user_id'] !== (int)$me['id'])) {
        mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این تیکت پیدا نشد.');
    }
    return $ticket;
}

const MOBILE_TICKET_STATUS_FA = ['open' => 'باز', 'answered' => 'پاسخ‌داده‌شده', 'closed' => 'بسته'];

function mobile_ticket_payload(array $t): array {
    return [
        'id' => (int)$t['id'],
        'subject' => (string)$t['subject'],
        'status' => (string)$t['status'],
        'status_label' => MOBILE_TICKET_STATUS_FA[$t['status']] ?? (string)$t['status'],
        'username' => (string)($t['username'] ?? ''),
        'updated_at' => jdate((string)($t['updated_at'] ?? $t['created_at'])),
    ];
}

function mobile_handle_tickets(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'tickets');
    $status = (string)($_GET['status'] ?? '');
    [$rows, $total] = ticket_list(mobile_is_admin($me) ? 0 : (int)$me['id'], $status, pager_page(), 30);
    mobile_ok(['tickets' => array_map('mobile_ticket_payload', $rows)], ['page' => pager_page(), 'pages' => pager_pages((int)$total, 30), 'total' => (int)$total]);
}

function mobile_handle_ticket(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'tickets');
    $ticket = mobile_ticket_access($me, (int)$params['id']);
    $replies = array_map(static fn(array $r): array => [
        'id' => (int)$r['id'],
        'username' => ticket_reply_author($ticket, $r),
        'role' => ticket_reply_role_label($ticket, $r),
        'is_support' => (bool)$r['is_admin_reply'],
        'mine' => (int)$r['user_id'] === (int)$me['id'],
        'body' => (string)$r['body'],
        'at' => jdate((string)$r['created_at']),
    ], ticket_replies((int)$ticket['id']));
    mobile_ok(mobile_ticket_payload($ticket) + ['replies' => $replies, 'can_set_status' => mobile_is_admin($me)]);
}

function mobile_handle_ticket_create(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'tickets');
    $subject = mobile_str($ctx['body'], 'subject', 160);
    $body = mobile_str($ctx['body'], 'body', 10000);
    if ($subject === '' || $body === '') mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'موضوع و متن پیام را کامل وارد کنید.');
    $id = ticket_create((int)$me['id'], (string)$me['username'], $subject, $body, $me['organization_id'] ?? null);
    audit((int)$me['id'], 'ticket.create', "#{$id} {$subject} (mobile)");
    mobile_ok(['id' => $id, 'message' => 'تیکت شما ثبت شد.'], [], 201);
}

function mobile_handle_ticket_reply(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_menu($me, 'tickets');
    $ticket = mobile_ticket_access($me, (int)$params['id']);
    $body = mobile_str($ctx['body'], 'body', 10000);
    if ($body === '') mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'متن پاسخ خالی است.');
    ticket_add_reply((int)$ticket['id'], (int)$me['id'], (string)$me['username'], $body, mobile_is_admin($me));
    audit((int)$me['id'], 'ticket.reply', '#' . (int)$ticket['id'] . ' (mobile)');
    mobile_ok(['status' => 'replied'], [], 201);
}

function mobile_handle_ticket_status(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_require_admin($me);
    $ticket = mobile_ticket_access($me, (int)$params['id']);
    $status = mobile_str($ctx['body'], 'status', 20);
    if (!isset(MOBILE_TICKET_STATUS_FA[$status])) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'وضعیت معتبر نیست.');
    ticket_set_status((int)$ticket['id'], $status);
    audit((int)$me['id'], 'ticket.status', '#' . (int)$ticket['id'] . " -> {$status} (mobile)");
    mobile_ok(['status' => $status]);
}

/* ==========================================================================
   Platform admin
   ========================================================================== */

/** Runs a COUNT(*) that may hit a table an older install has not migrated yet: null then. */
function mobile_safe_count(string $sql, array $args = []): ?int {
    try {
        $st = db()->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    } catch (Throwable) {
        return null;
    }
}

function mobile_handle_admin_overview(array $ctx, array $params): void {
    mobile_require_admin($ctx['me']);
    $today = dashboard_today_counts(null);
    mobile_ok([
        'today' => $today,
        'queued' => dashboard_queued_count(null),
        'counts' => [
            'users' => mobile_safe_count('SELECT COUNT(*) FROM ellsms_meta WHERE panel_access = 1'),
            'registrations_pending' => mobile_safe_count("SELECT COUNT(*) FROM ellsms_registration_requests WHERE state = 'pending_admin_approval'"),
            'kyc_pending' => mobile_safe_count("SELECT COUNT(*) FROM ellsms_profile_documents WHERE review_status = 'pending'"),
            'tickets_open' => mobile_safe_count("SELECT COUNT(*) FROM ellsms_tickets WHERE status = 'open'"),
            'alerts_open' => mobile_safe_count("SELECT COUNT(*) FROM ellsms_alert_incidents WHERE status = 'open'"),
            'manual_payments_pending' => function_exists('manual_payments_pending_count') ? (static function (): ?int { try { return manual_payments_pending_count(null); } catch (Throwable) { return null; } })() : null,
            'mobile_devices' => mobile_safe_count('SELECT COUNT(*) FROM ellsms_mobile_tokens WHERE revoked_at IS NULL AND expires_at > NOW()'),
        ],
        'links' => [
            ['key' => 'registrations', 'label' => 'درخواست‌های ثبت‌نام', 'href' => '/registration-requests.php'],
            ['key' => 'kyc', 'label' => 'بررسی احراز هویت', 'href' => '/kyc-review.php'],
            ['key' => 'alerts', 'label' => 'هشدارها', 'href' => '/admin/alerts'],
            ['key' => 'payments', 'label' => 'پرداخت‌های دستی', 'href' => '/manual-payments.php'],
            ['key' => 'queue', 'label' => 'مانیتورینگ صف‌ها', 'href' => '/admin/queue/monitor'],
        ],
    ]);
}

function mobile_handle_admin_alerts(array $ctx, array $params): void {
    mobile_require_admin($ctx['me']);
    try {
        $rows = db()->query("SELECT id, severity, status, title, message, last_fired_at, fire_count FROM ellsms_alert_incidents
                             WHERE status IN ('open','acknowledged') ORDER BY FIELD(severity,'emergency','critical','warning'), last_fired_at DESC LIMIT 50")->fetchAll();
    } catch (Throwable) {
        $rows = [];
    }
    mobile_ok(['alerts' => array_map(static fn(array $a): array => [
        'id' => (int)$a['id'],
        'severity' => (string)$a['severity'],
        'status' => (string)$a['status'],
        'title' => (string)$a['title'],
        'message' => mb_strimwidth((string)$a['message'], 0, 600, '…'),
        'last_fired_at' => jdate((string)$a['last_fired_at']),
        'count' => (int)$a['fire_count'],
    ], $rows)]);
}

function mobile_handle_admin_users(array $ctx, array $params): void {
    mobile_require_admin($ctx['me']);
    $q = trim(from_persian_digits((string)($_GET['q'] ?? '')));
    $total = backend_search_panel_users($q, 1, 0)['total'];
    [$page, $offset] = pager_offset($total, 30);
    $found = backend_search_panel_users($q, 30, $offset);
    mobile_ok(['users' => array_map(static fn(array $u): array => [
        'id' => (int)$u['id'],
        'username' => (string)$u['username'],
        'full_name' => trim((string)$u['first_name'] . ' ' . (string)$u['last_name']),
        'mobile' => (string)$u['mobile'],
        'email' => (string)($u['email'] ?? ''),
        // A revoked account stays in the list as inactive; panel_access tells why.
        'active' => (bool)$u['active'] && (bool)$u['panel_access'],
        'panel_access' => (bool)$u['panel_access'],
        'is_admin' => (bool)$u['is_admin'],
        'credit' => (int)$u['credit'],
        'vip' => vip_is((int)$u['id']),
        'panel_path' => $u['panel_access'] ? '/users.php?edit=' . (int)$u['id'] : '/users.php',
    ], $found['rows'])], ['page' => $page, 'pages' => pager_pages($total, 30), 'total' => $total]);
}
