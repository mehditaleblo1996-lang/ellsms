<?php
/**
 * ELLSMS — the mobile API's platform-admin screens (/api/mobile/v1/admin/*, docs/mobile-admin.md):
 * «مرکز پایش API», «مانیتورینگ صف‌ها», one user's profile with the admin's actions on it, and
 * acknowledging an alert.
 *
 * Every write goes through the same helper, guard and audit line as the matching form on the panel
 * page (public/users.php, public/alerts.php), so a change made on the phone is indistinguishable from
 * one made on the panel. Nothing here widens what a platform admin may do.
 */

declare(strict_types=1);

require_once __DIR__ . '/Observability/ApiMonitor.php';
require_once __DIR__ . '/QueueMonitor.php';

/** Upper bound of one manual credit change from the phone (Rial) — a guard against a typing slip. */
const MOBILE_ADMIN_CREDIT_MAX_RIAL = 100_000_000_000;

/* ==========================================================================
   «مرکز پایش API»
   ========================================================================== */

/** state => [Persian label, level ok|warn|error] — the wording of the panel page. */
const MOBILE_API_MONITOR_STATES = [
    'healthy' => ['اتصال فعال', 'ok'],
    'catching_up' => ['در حال همگام‌سازی', 'warn'],
    'draining' => ['تخلیه صف محلی', 'warn'],
    'backpressure' => ['ظرفیت صف محدود شده', 'warn'],
    'disconnected' => ['قطع اتصال لبه', 'error'],
    'collector_stale' => ['گردآورنده پاسخ نمی‌دهد', 'error'],
    'unconfigured_or_disconnected' => ['گردآورنده آماده نیست', 'warn'],
    'disabled' => ['پایش غیرفعال', 'off'],
    'unconfigured' => ['پایش پیکربندی نشده', 'off'],
    'unavailable' => ['سرویس پاسخ نمی‌دهد', 'error'],
];

const MOBILE_API_MONITOR_RANGES = ['1h', '24h', '7d', '30d'];
const MOBILE_API_MONITOR_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS', 'OTHER'];
const MOBILE_API_MONITOR_STATUSES = ['2xx', '3xx', '4xx', '429', '499', '5xx', '502', '504'];

/** @return list<string> the monitored routes, as the panel's filter lists them. */
function mobile_api_monitor_routes(): array {
    $routes = json_decode((string)@file_get_contents(dirname(__DIR__) . '/ops/api-monitor/routes.json'), true);
    return array_merge(is_array($routes) ? array_values(array_filter($routes, 'is_string')) : [], ['/api/other']);
}

/**
 * Pure: the reader's filters from the query string. Only the public ones: the private filters (exact
 * IP, organization, key, user) and showing full IPs stay on the panel page, which audits them.
 */
function mobile_api_monitor_filters(array $query, array $routes): array {
    $pick = static fn(string $key, array $allowed, string $default): string =>
        in_array($query[$key] ?? null, $allowed, true) ? $query[$key] : $default;
    return [
        'range' => $pick('range', MOBILE_API_MONITOR_RANGES, '1h'),
        'route' => $pick('route', $routes, 'all'),
        'method' => $pick('method', MOBILE_API_MONITOR_METHODS, 'all'),
        'status' => $pick('status', MOBILE_API_MONITOR_STATUSES, 'all'),
        'reveal' => false,
    ];
}

/**
 * Pure: the reader's buckets as chart points {t, rps, s429, s5}, all three per second; null = the
 * collector did not cover that bucket, which is not the same as zero.
 */
function mobile_api_monitor_points(array $buckets): array {
    $buckets = array_values(array_filter($buckets, 'is_array'));
    $step = count($buckets) > 1 ? max(1, (int)$buckets[1]['bucket'] - (int)$buckets[0]['bucket']) : 1;
    $rate = static fn(mixed $n): ?float => $n === null ? null : round((float)$n / $step, 3);
    return array_map(static fn(array $b): array => [
        't' => (int)$b['bucket'],
        'rps' => isset($b['rps']) ? round((float)$b['rps'], 3) : null,
        's429' => $rate($b['s429'] ?? null),
        's5' => $rate($b['s5'] ?? null),
    ], $buckets);
}

/** Pure: the reader's snapshot in the app's shape (public/assets/js/api-monitor.js draws the same). */
function mobile_api_monitor_payload(array $data, array $usernames = []): array {
    $collector = is_array($data['collector'] ?? null) ? $data['collector'] : [];
    $ok = ($data['state'] ?? '') === 'ok';
    $state = (string)($collector['state'] ?? ($data['state'] ?? 'unavailable'));
    if (!$ok && in_array($data['state'] ?? '', ['disabled', 'unconfigured', 'unavailable'], true)) $state = (string)$data['state'];
    [$label, $level] = MOBILE_API_MONITOR_STATES[$state] ?? ['وضعیت نامشخص', 'warn'];
    $out = [
        'available' => $ok,
        'state' => $state,
        'state_label' => $label,
        'level' => $level,
        'last_success' => isset($collector['last_success']) ? (int)$collector['last_success'] : null,
        'collector' => array_map(static fn(mixed $v): ?float => is_numeric($v) ? (float)$v : null, array_intersect_key(
            $collector + array_fill_keys(['lag_seconds', 'pending', 'gaps', 'dropped', 'parse_errors', 'expired', 'ingested'], null),
            array_flip(['lag_seconds', 'pending', 'gaps', 'dropped', 'parse_errors', 'expired', 'ingested'])
        )),
    ];
    if (!$ok) return $out;

    $live = array_values(array_filter((array)($data['live'] ?? []), 'is_array'));
    $complete = array_values(array_filter($live, static fn(array $b): bool => !empty($b['complete']) && isset($b['rps'])));
    $recent = $complete === [] ? null : end($complete);
    // The live number is only shown while the collector is healthy and the last bucket is fresh.
    $fresh = $recent !== null && ($collector['state'] ?? '') === 'healthy' && (int)($data['snapshot_at'] ?? 0) - (int)$recent['bucket'] <= 6;
    $covered = !empty($data['window']['coverage_complete']);
    $totals = (array)($data['totals'] ?? []);
    $known = $covered || !empty($totals['n']);
    $metric = static fn(string $k): ?float => $known && isset($totals[$k]) && is_numeric($totals[$k]) ? (float)$totals[$k] : null;
    $int = static fn(array $row, string $k): int => (int)($row[$k] ?? 0);
    $top = (array)($data['top'] ?? []);

    return $out + [
        'rps' => $fresh ? round((float)$recent['rps'], 2) : null,
        'coverage_complete' => $covered,
        'bucket_seconds' => (int)($data['window']['bucket_seconds'] ?? 0),
        'totals' => array_combine($keys = ['n', 's2', 's3', 's4', 's429', 's499', 's5', 's502', 's504', 'avg_ms', 'avg_upstream_ms', 'p50', 'p95', 'p99'], array_map($metric, $keys)),
        'live' => mobile_api_monitor_points($live),
        'history' => mobile_api_monitor_points((array)($data['history'] ?? [])),
        'top_available' => ($top['state'] ?? '') === 'ok',
        'routes' => array_map(static fn(array $r): array => [
            'route' => (string)($r['route'] ?? ''), 'method' => (string)($r['method'] ?? ''),
            'n' => $int($r, 'n'), 's429' => $int($r, 's429'), 's5' => $int($r, 's5'),
        ], array_slice((array)($top['routes'] ?? []), 0, 12)),
        // Masked networks, as on the panel without «نمایش IP کامل».
        'ips' => array_map(static fn(array $r): array => [
            'label' => (string)($r['ip_label'] ?? ''), 'n' => $int($r, 'n'), 's429' => $int($r, 's429'), 's5' => $int($r, 's5'),
        ], array_slice((array)($top['ips'] ?? []), 0, 12)),
        'users' => array_map(static fn(array $r): array => [
            'id' => $int($r, 'authenticated_user_id'),
            'username' => (string)($usernames[$int($r, 'authenticated_user_id')] ?? ''),
            'kind' => (string)($r['auth_kind'] ?? 'unknown'),
            'n' => $int($r, 'n'), 's429' => $int($r, 's429'), 's5' => $int($r, 's5'),
        ], array_slice((array)($top['actors'] ?? []), 0, 12)),
    ];
}

/** GET /admin/api-monitor?range=&route=&method=&status= — the traffic snapshot (app/Observability/ApiMonitor.php). */
function mobile_handle_admin_api_monitor(array $ctx, array $params): void {
    mobile_require_admin($ctx['me']);
    $routes = mobile_api_monitor_routes();
    $filters = mobile_api_monitor_filters($_GET, $routes);
    $data = api_monitor_fetch($filters);
    $ids = array_values(array_filter(array_map(static fn(mixed $r): int => is_array($r) ? (int)($r['authenticated_user_id'] ?? 0) : 0, (array)($data['top']['actors'] ?? []))));
    $payload = mobile_api_monitor_payload($data, $ids !== [] ? backend_usernames_by_ids($ids) : []);
    unset($filters['reveal']);
    // The filter's choices only when asked for: a live screen polls this route every few seconds.
    if (!empty($_GET['options'])) {
        $payload['options'] = ['routes' => $routes, 'methods' => MOBILE_API_MONITOR_METHODS, 'statuses' => MOBILE_API_MONITOR_STATUSES];
    }
    mobile_ok($payload + ['filters' => $filters, 'web_path' => '/admin/api-monitor']);
}

/* ==========================================================================
   «مانیتورینگ صف‌ها»
   ========================================================================== */

/** Pure: the queue snapshot in the app's shape. */
function mobile_queue_payload(array $snap, array $definitions, array $usernames = []): array {
    $totals = ['ready' => 0, 'delayed' => 0, 'processing' => 0, 'stale' => 0];
    $oldest = null;
    $queues = [];
    foreach ($definitions as $key => $def) {
        $q = $snap['queues'][$key] ?? null;
        $queues[] = ['key' => $key, 'label' => $def['label'], 'description' => $def['description'], 'readable' => $q !== null,
            'ready' => (int)($q['ready'] ?? 0), 'delayed' => isset($q['delayed']) ? (int)$q['delayed'] : null,
            'processing' => (int)($q['processing'] ?? 0), 'stale' => (int)($q['stale'] ?? 0),
            'oldest_age' => $q['oldest_age'] ?? null, 'oldest_label' => queue_monitor_age_label($q['oldest_age'] ?? null)];
        if ($q === null || $key === 'import') continue; // import rows are files, not messages
        foreach ($totals as $field => $_) $totals[$field] += (int)($q[$field] ?? 0);
        if ($q['oldest_age'] !== null) $oldest = max($oldest ?? 0, (int)$q['oldest_age']);
    }
    $bulk = $snap['queues']['bulk'] ?? null;
    $types = ['p2p' => 'نظیربه‌نظیر', 'smart' => 'هوشمند', 'gradual' => 'تدریجی', 'onetomany' => 'پیامک انبوه'];
    return [
        'generated_at' => (int)$snap['generated_at'],
        'totals' => $totals + ['workers' => (int)$snap['workers'], 'oldest_age' => $oldest, 'oldest_label' => queue_monitor_age_label($oldest)],
        // Messages are ready but none is being sent: the worker or the gateways need a look.
        'stalled' => $bulk !== null && $bulk['ready'] > 0 && $bulk['processing'] === 0 && ($bulk['oldest_age'] ?? 0) > 120,
        'draining' => (int)($snap['draining'] ?? 0),
        'queues' => $queues,
        'jobs' => array_map(static function (array $j) use ($types, $usernames): array {
            $total = max(0, (int)$j['total_rows']);
            $done = (int)$j['sent_rows'] + (int)$j['failed_rows'];
            return ['id' => (int)$j['id'], 'title' => (string)$j['title'], 'type' => $types[(string)$j['type']] ?? (string)$j['type'],
                'username' => (string)($usernames[(int)$j['user_id']] ?? ('#' . (int)$j['user_id'])),
                'status_label' => (string)$j['status'] === 'processing' ? 'در حال ارسال' : 'در انتظار',
                'pending' => (int)$j['pending_count'], 'processing' => (int)$j['processing_count'], 'total' => $total,
                'progress' => $total > 0 ? min(100, (int)floor($done * 100 / $total)) : 0];
        }, $snap['jobs']),
        'providers' => array_map(static fn(array $p): array => [
            'name' => $p['provider_key'], 'status' => $p['status'], 'status_label' => provider_health_status_label($p['status'])['label'],
            'failures' => $p['consecutive_failures'],
        ], $snap['providers']),
    ];
}

/** GET /admin/queues — the shared, cached queue snapshot. Emptying a queue stays on the panel page. */
function mobile_handle_admin_queues(array $ctx, array $params): void {
    mobile_require_admin($ctx['me']);
    $snap = queue_monitor_snapshot();
    $names = backend_usernames_by_ids(array_map(static fn(array $j): int => (int)$j['user_id'], $snap['jobs']));
    mobile_ok(mobile_queue_payload($snap, queue_monitor_definitions(), $names) + ['web_path' => '/admin/queue/monitor']);
}

/* ==========================================================================
   One user
   ========================================================================== */

/** The ELLSMS-managed account of the route's {id}, or 404 — the one gate of every action here. */
function mobile_admin_target(array $ctx, array $params): array {
    mobile_require_admin($ctx['me']);
    $target = resolve_ellsms_managed_user((int)$params['id']);
    if (!$target) {
        $row = backend_find_user_by_id((int)$params['id']);
        if ($row && !$row['deleted']) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این حساب غیرفعال است. برای فعال‌سازی دوباره، از فهرست «کاربران» در پنل وب استفاده کنید.');
    }
    if (!$target) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'این حساب در محدوده‌ی مدیریت داتیس رایان گستر ایرانیان نیست یا یافت نشد.');
    return $target;
}

/** 422 with a Persian message. */
function mobile_admin_invalid(string $message, string $field): never {
    mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, $message, [$field => 'invalid']);
}

/** The switches of «تنظیمات و دسترسی‌ها» (app/views/user_admin_header.php) with their current state. */
function mobile_admin_user_settings(array $user, bool $isSelf): array {
    $id = (int)$user['id'];
    $since = static function (?string $at, ?int $by): string {
        if ($at === null) return '';
        return 'از ' . jdate_from_utc($at) . ($by !== null ? ' — ' . (backend_usernames_by_ids([$by])[$by] ?? '#' . $by) : '');
    };
    $row = static fn(string $key, string $title, string $description, bool $on, string $onLabel = 'فعال', string $offLabel = 'غیرفعال', string $meta = '', string $locked = ''): array =>
        ['key' => $key, 'title' => $title, 'description' => $description, 'on' => $on, 'state_label' => $on ? $onLabel : $offLabel, 'meta' => $meta, 'locked' => $locked];
    $rows = [
        $row('admin', 'نقش مدیر', 'مدیر به همه‌ی بخش‌های مدیریتی، همه‌ی کاربران و همه‌ی خطوط دسترسی دارد.', (bool)$user['is_admin'], 'مدیر', 'کاربر عادی', '',
            $isSelf ? 'نقش مدیر حساب خودتان را نمی‌توانید تغییر دهید.' : ''),
        $row('twofa', 'ورود دومرحله‌ای', 'هنگام ورود، علاوه بر رمز عبور، کد یکبارمصرف پیامکی (یا برنامه‌ی احراز هویت) خواسته می‌شود.', (bool)$user['twofa_enabled']),
    ];
    if (vip_available()) {
        $vip = vip_details($id);
        $rows[] = $row('vip', 'مشتری ویژه', 'در فهرست کاربران و گزارش‌ها با نشان «★ ویژه» مشخص و قابل فیلتر می‌شود.', $vip !== null, 'ویژه', 'عادی',
            $vip ? $since($vip['marked_at'], $vip['marked_by']) : '');
    }
    if (p2p_auto_send_available()) {
        $auto = p2p_auto_send_details($id);
        $rows[] = $row('p2p_auto_send', 'ارسال خودکار نظیر به نظیر', 'فایل‌های حجیم نظیر به نظیر پس از بارگذاری، بدون تأیید شروع به ارسال می‌کنند.', $auto !== null, 'بدون تأیید', 'با تأیید',
            $auto ? $since($auto['set_at'], $auto['set_by']) : '');
    }
    if (optout_suffix_user_column_available()) {
        $rows[] = $row('optout_suffix', 'افزودن «لغو۱۱» به انتهای پیام', '«لغو۱۱» در یک خط جدید به انتهای پیام‌هایی که این کاربر از پنل می‌فرستد اضافه می‌شود؛ روی API اثری ندارد.', optout_suffix_for_user($id, true));
    }
    return $rows;
}

/** One user's profile card, facts and settings — what /users.php?edit=… shows at the top. */
function mobile_admin_user_payload(array $me, array $user): array {
    $id = (int)$user['id'];
    $isSelf = $id === (int)$me['id'];
    $orgId = (int)(user_default_organization_id($id) ?? user_primary_organization_id_for_display($id) ?? 0);
    $org = $orgId > 0 ? organization_membership($id, $orgId) : null;
    $profile = $orgId > 0 ? profile_organization_get($orgId) : null;
    $customer = customer_account($id);
    $lines = $user['is_admin'] ? [] : array_map(static fn(array $n): string => (string)$n['number'], user_sendable_numbers([
        'id' => $id, 'role' => 'user', 'organization_id' => $orgId ?: null, 'originator' => (string)$user['originator'],
    ]));
    $st = db()->prepare("SELECT created_at, ip FROM ellsms_audit_log WHERE user_id = ? AND action IN ('login', 'login_2fa', 'login_totp') ORDER BY id DESC LIMIT 1");
    $st->execute([$id]);
    $login = $st->fetch() ?: null;
    $expires = $customer['expires_on'] ?? null;
    return [
        'id' => $id,
        'username' => (string)$user['username'],
        'full_name' => trim((string)$user['first_name'] . ' ' . (string)$user['last_name']),
        'mobile' => (string)($user['mobile'] ?? ''),
        'email' => (string)($user['email'] ?? ''),
        'organization' => (string)($org['name'] ?? $org['organization_name'] ?? ''),
        'is_self' => $isSelf,
        'is_admin' => (bool)$user['is_admin'],
        'vip' => vip_is($id),
        'active' => (bool)$user['active'] && !$user['deleted'],
        'suspended' => !empty($customer['suspended']),
        'expired' => $expires !== null && $expires < date('Y-m-d'),
        'expires_on' => $expires !== null ? jdate($expires, false) : null,
        'customer_type' => customer_type_label($customer),
        'account_type' => $profile ? (PROFILE_ACCOUNT_TYPES[$profile['account_type'] ?? 'individual'] ?? '') : '',
        'credit' => (int)$user['credit'],
        'sent_count' => (int)(backend_outbound_sent_counts_for_users([$id])[$id] ?? 0),
        'all_lines' => (bool)$user['is_admin'],
        'lines' => array_slice($lines, 0, 50),
        'last_login' => $login ? ['at' => jdate_from_utc((string)$login['created_at']), 'ip' => (string)($login['ip'] ?? '')] : null,
        'min_purchase' => credit_purchase_user_min_available() ? ['count' => credit_purchase_user_min($id), 'max' => CREDIT_PURCHASE_MAX_COUNT] : null,
        'settings' => mobile_admin_user_settings($user, $isSelf),
        'can_revoke' => can_demote_or_revoke($me, $id),
        'panel_path' => '/users.php?edit=' . $id,
    ];
}

function mobile_admin_user_respond(array $ctx, int $id, string $message): void {
    $user = resolve_ellsms_managed_user($id);
    mobile_ok(['message' => $message, 'user' => $user ? mobile_admin_user_payload($ctx['me'], $user) : null]);
}

/** GET /admin/users/{id} */
function mobile_handle_admin_user(array $ctx, array $params): void {
    $target = mobile_admin_target($ctx, $params);
    mobile_ok(mobile_admin_user_payload($ctx['me'], $target));
}

/**
 * POST /admin/users/{id}/credit — {amount (Rial, negative to take back), reason?, request_id}.
 * request_id is the app's own id of this one change: sending it again (a lost answer on a bad
 * network) returns the first result instead of changing the credit twice.
 */
function mobile_handle_admin_user_credit(array $ctx, array $params): void {
    $target = mobile_admin_target($ctx, $params);
    $id = (int)$target['id'];
    $raw = str_replace([',', '٬', ' '], '', from_persian_digits(mobile_str($ctx['body'], 'amount', 20)));
    if (!preg_match('/^-?\d{1,12}$/', $raw) || (int)$raw === 0 || abs((int)$raw) > MOBILE_ADMIN_CREDIT_MAX_RIAL) {
        mobile_admin_invalid('مبلغ باید عددی غیر از صفر و حداکثر ' . to_persian_digits(number_format(MOBILE_ADMIN_CREDIT_MAX_RIAL)) . ' ریال باشد.', 'amount');
    }
    $amount = (int)$raw;
    $requestId = mobile_str($ctx['body'], 'request_id', 64);
    if (!preg_match('/^[A-Za-z0-9-]{16,64}$/D', $requestId)) mobile_admin_invalid('درخواست ناقص است؛ دوباره تلاش کنید.', 'request_id');
    $reason = mobile_str($ctx['body'], 'reason', 300) ?: 'تنظیم دستی اعتبار توسط مدیر';
    $result = wallet_manual_adjustment($id, $amount, (int)$ctx['me']['id'], $reason, 'mobile_user_credit:' . (int)$ctx['me']['id'] . ':' . $id . ':' . sha1($requestId));
    if (empty($result['ok'])) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'تغییر اعتبار ممکن نشد؛ دوباره تلاش کنید.');
    if (empty($result['replayed'])) {
        audit((int)$ctx['me']['id'], 'user.credit', "#{$id} " . ($amount >= 0 ? '+' : '') . $amount . ' — ' . $reason);
        Logger::info('user.credit_adjusted', ['actor_id' => $ctx['me']['id'], 'target_id' => $id, 'amount' => $amount, 'reason' => $reason, 'via' => 'mobile']);
    }
    mobile_admin_user_respond($ctx, $id, 'اعتبار به میزان ' . to_persian_digits(number_format(abs($amount))) . ' ریال ' . ($amount > 0 ? 'افزایش' : 'کاهش') . ' یافت.');
}

/** POST /admin/users/{id}/password — {password}. Signs that account out everywhere, its app included. */
function mobile_handle_admin_user_password(array $ctx, array $params): void {
    $target = mobile_admin_target($ctx, $params);
    $id = (int)$target['id'];
    // Not mobile_str(): spaces at either end belong to the password.
    $password = $ctx['body']['password'] ?? '';
    $password = is_string($password) ? $password : '';
    if (($error = password_policy_error($password, (string)$target['username'])) !== null) mobile_admin_invalid($error, 'password');
    account_password_set($id, $password);
    audit((int)$ctx['me']['id'], 'user.password_reset', "#{$id}");
    Logger::info('user.password_reset', ['actor_id' => $ctx['me']['id'], 'target_id' => $id, 'via' => 'mobile']);
    mobile_admin_user_respond($ctx, $id, 'رمز عبور تغییر کرد و این حساب از همه‌ی دستگاه‌ها خارج شد.');
}

/** POST /admin/users/{id}/settings — {key, on}: one switch, by the state wanted (repeating it changes nothing). */
function mobile_handle_admin_user_setting(array $ctx, array $params): void {
    $target = mobile_admin_target($ctx, $params);
    $id = (int)$target['id'];
    $actor = (int)$ctx['me']['id'];
    $key = mobile_str($ctx['body'], 'key', 40);
    if (!is_bool($ctx['body']['on'] ?? null)) mobile_admin_invalid('وضعیت خواسته‌شده مشخص نیست.', 'on');
    $on = $ctx['body']['on'];
    $setting = array_values(array_filter(mobile_admin_user_settings($target, $id === $actor), static fn(array $s): bool => $s['key'] === $key))[0] ?? null;
    if ($setting === null) mobile_admin_invalid('این تنظیم روی این سرور موجود نیست.', 'key');
    if ($setting['locked'] !== '') mobile_fail(403, ApiResponse::CODE_FORBIDDEN, $setting['locked']);
    if ($setting['on'] !== $on) {
        switch ($key) {
            case 'admin':
                db()->prepare('UPDATE ellsms_meta SET is_admin = ? WHERE user_id = ?')->execute([$on ? 1 : 0, $id]);
                audit($actor, 'user.toggle_admin', "#{$id}");
                Logger::info('user.toggle_admin', ['actor_id' => $actor, 'target_id' => $id, 'via' => 'mobile']);
                break;
            case 'twofa':
                db()->prepare('UPDATE ellsms_meta SET twofa_enabled = ? WHERE user_id = ?')->execute([$on ? 1 : 0, $id]);
                audit($actor, 'user.toggle_2fa', "#{$id}");
                break;
            case 'vip': vip_set($id, $on, $actor); break;
            case 'p2p_auto_send': p2p_auto_send_set($id, $on, $actor); break;
            case 'optout_suffix': optout_suffix_set_for_user($id, $on, $actor); break;
        }
    }
    mobile_admin_user_respond($ctx, $id, '«' . $setting['title'] . '» ' . ($on ? 'فعال شد.' : 'غیرفعال شد.'));
}

/** POST /admin/users/{id}/min-purchase — {count}; null or empty returns the user to the general rule. */
function mobile_handle_admin_user_min_purchase(array $ctx, array $params): void {
    $target = mobile_admin_target($ctx, $params);
    $id = (int)$target['id'];
    if (!credit_purchase_user_min_available()) mobile_admin_invalid('این تنظیم روی این سرور موجود نیست.', 'count');
    $raw = str_replace([',', '٬', ' '], '', from_persian_digits(mobile_str($ctx['body'], 'count', 20)));
    $count = $raw === '' ? null : (int)$raw;
    if ($raw !== '' && (!ctype_digit($raw) || $count < 1 || $count > CREDIT_PURCHASE_MAX_COUNT)) {
        mobile_admin_invalid('حداقل تعداد خرید باید عددی بین ۱ و ' . to_persian_digits(number_format(CREDIT_PURCHASE_MAX_COUNT)) . ' باشد.', 'count');
    }
    credit_purchase_user_min_set($id, $count, (int)$ctx['me']['id']);
    mobile_admin_user_respond($ctx, $id, $count !== null
        ? 'این کاربر از این پس کمتر از ' . to_persian_digits(number_format($count)) . ' پیامک نمی‌تواند بخرد.'
        : 'حداقل خرید این کاربر دوباره از تنظیمات عمومی پیروی می‌کند.');
}

/** POST /admin/users/{id}/revoke — takes the account's access to the panel away (never one's own). */
function mobile_handle_admin_user_revoke(array $ctx, array $params): void {
    $target = mobile_admin_target($ctx, $params);
    $id = (int)$target['id'];
    if (!can_demote_or_revoke($ctx['me'], $id)) mobile_fail(403, ApiResponse::CODE_FORBIDDEN, 'شما نمی‌توانید این عملیات را روی حساب خودتان انجام دهید.');
    db()->prepare('UPDATE ellsms_meta SET panel_access = 0, is_admin = 0 WHERE user_id = ?')->execute([$id]);
    audit((int)$ctx['me']['id'], 'user.revoke_access', "#{$id}");
    Logger::info('user.revoke_access', ['actor_id' => $ctx['me']['id'], 'target_id' => $id, 'via' => 'mobile']);
    mobile_ok(['message' => 'دسترسی این حساب به پنل لغو شد.', 'user' => null]);
}

/* ==========================================================================
   Alerts
   ========================================================================== */

/** POST /admin/alerts/{id}/ack — stops the alert's repeat notifications; it closes itself once the cause clears. */
function mobile_handle_admin_alert_ack(array $ctx, array $params): void {
    mobile_require_admin($ctx['me']);
    if (!AlertManager::acknowledge((int)$params['id'], (int)$ctx['me']['id'])) {
        mobile_fail(409, ApiResponse::CODE_VALIDATION_FAILED, 'این هشدار قابل تأیید نیست (یافت نشد یا قبلاً تأیید/برطرف شده).');
    }
    mobile_ok(['message' => 'هشدار تأیید شد؛ دیگر تکرار نمی‌شود.']);
}
