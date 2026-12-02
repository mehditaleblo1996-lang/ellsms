<?php
/**
 * ELLSMS — targeted sending from the Android app (docs/mobile-app.md «Targeted sending»):
 *   - «ارسال با کد پستی» (aimed bulk, app/AimedBulk.php): filters → background count → request →
 *     priced in the background → confirm / cancel;
 *   - «ارسال منطقه‌ای» (regional bulk through Vesal, app/RegionalBulk.php): area → count → request
 *     (priced at once) → confirm / cancel;
 *   - «ارسال پیام منطقه‌ای (LBA)» (app/Lba.php), its simple send: an area drawn on the map, the time
 *     window and filters → the provider builds the audience → send per operator; the specialised
 *     kinds (welcome, club, periodic, gray lists) stay on the panel page inside the app.
 * Each route calls the same functions as the panel page, which keep their own checks (service on,
 * KYC gate, line allowed, content policy, wallet reservation).
 */

declare(strict_types=1);

require_once __DIR__ . '/MobileApi.php';

/* ==========================================================================
   Aimed bulk — send by postal code
   ========================================================================== */

function mobile_aimed_gate(array $me): void {
    mobile_require_menu($me, 'aimed_bulk');
    mobile_require_permission($me, Permissions::MESSAGES_SEND);
    if (!mobile_is_admin($me) && !aimed_bulk_enabled()) mobile_fail(503, ApiResponse::CODE_SERVICE_UNAVAILABLE, 'ارسال با کد پستی فعال نیست.');
}

function mobile_aimed_criteria(array $body): array {
    $in = [];
    foreach (['postal_code', 'province_code', 'city_code', 'prefix', 'sim', 'pick', 'range_from', 'range_to'] as $k) {
        if (isset($body[$k]) && is_scalar($body[$k])) $in[$k] = (string)$body[$k];
    }
    $c = aimed_bulk_criteria($in);
    if (!$c['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$c['error']);
    return $c['criteria'];
}

const MOBILE_AIMED_STATUS_FA = ['staging' => 'در حال آماده‌سازی', 'priced' => 'آماده‌ی تأیید', 'confirmed' => 'تأییدشده', 'cancelled' => 'لغوشده', 'failed' => 'ناموفق'];

function mobile_aimed_payload(array $row): array {
    $p = aimed_bulk_request_public($row);
    $p['id'] = (int)$p['id'];
    $p['status_label'] = MOBILE_AIMED_STATUS_FA[$p['status']] ?? $p['status'];
    $p['filters_label'] = aimed_bulk_criteria_label(json_decode((string)$row['criteria_json'], true) ?: []);
    $p['created_fa'] = jdate_from_utc((string)$row['created_at']);
    $p['bulk_job_id'] = $p['bulk_job_id'] !== null ? (int)$p['bulk_job_id'] : null;
    return $p;
}

function mobile_handle_aimed_meta(array $ctx, array $params): void {
    mobile_aimed_gate($ctx['me']);
    mobile_ok(['provinces' => aimed_bulk_provinces(), 'limit' => aimed_bulk_max_recipients(),
        'requests' => array_map('mobile_aimed_payload', aimed_bulk_list($ctx['me'], 30))]);
}

function mobile_handle_aimed_cities(array $ctx, array $params): void {
    mobile_aimed_gate($ctx['me']);
    $code = (string)$params['code'];
    mobile_ok(['cities' => ctype_digit($code) ? aimed_bulk_cities((int)$code) : []]);
}

/** POST /aimed/count — counted in the background; the app asks again until status is "done". */
function mobile_handle_aimed_count(array $ctx, array $params): void {
    mobile_aimed_gate($ctx['me']);
    try {
        $count = aimed_bulk_count_request(mobile_aimed_criteria($ctx['body']));
    } catch (PDOException) {
        mobile_fail(503, ApiResponse::CODE_SERVICE_UNAVAILABLE, 'شمارش هنوز روی این سرور آماده نیست.');
    }
    $pending = in_array($count['status'], ['queued', 'counting'], true);
    mobile_ok([
        'status' => $pending ? 'counting' : (string)$count['status'],
        'matched' => $count['status'] === 'done' ? min((int)$count['matched'], (int)$count['cap']) : null,
        'more_than_limit' => $count['status'] === 'done' ? (bool)$count['capped'] : null,
        'limit' => (int)$count['cap'],
        'error' => $count['error'],
    ]);
}

function mobile_handle_aimed_create(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_aimed_gate($me);
    $b = $ctx['body'];
    $text = optout_suffix_maybe(sms_text_from_form($b['text'] ?? ''), optout_suffix_for_user((int)$me['id']));
    if ($text === '') mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, 'متن پیام را بنویسید.');
    $count = isset($b['count']) && (int)$b['count'] > 0 ? (int)$b['count'] : null;
    $r = aimed_bulk_create($me, mobile_aimed_criteria($b), mobile_str($b, 'originator', 30), $text, $count, mobile_str($b, 'title', 160));
    if (!$r['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    audit((int)$me['id'], 'mobile.aimed.create', '#' . (int)$r['id']);
    mobile_ok(mobile_aimed_payload((array)aimed_bulk_find((int)$r['id'], $me)), [], 201);
}

function mobile_aimed_find(array $me, int $id): array {
    $row = aimed_bulk_find($id, $me);
    if ($row === null) mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'درخواست پیدا نشد.');
    return $row;
}

function mobile_handle_aimed_get(array $ctx, array $params): void {
    mobile_aimed_gate($ctx['me']);
    mobile_ok(mobile_aimed_payload(mobile_aimed_find($ctx['me'], (int)$params['id'])));
}

function mobile_handle_aimed_confirm(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_aimed_gate($me);
    $row = mobile_aimed_find($me, (int)$params['id']);
    if ($row['status'] !== 'priced') mobile_fail(409, ApiResponse::CODE_CONFLICT, 'فقط درخواست قیمت‌گذاری‌شده را می‌توان تأیید کرد.');
    $r = aimed_bulk_confirm($me, (int)$row['id']);
    if (!$r['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    audit((int)$me['id'], 'mobile.aimed.confirm', '#' . (int)$row['id']);
    mobile_ok(mobile_aimed_payload((array)aimed_bulk_find((int)$row['id'], $me)));
}

function mobile_handle_aimed_cancel(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_aimed_gate($me);
    $row = mobile_aimed_find($me, (int)$params['id']);
    if (!aimed_bulk_cancel($me, (int)$row['id'])) mobile_fail(409, ApiResponse::CODE_CONFLICT, 'این درخواست دیگر قابل لغو نیست.');
    mobile_ok(mobile_aimed_payload((array)aimed_bulk_find((int)$row['id'], $me)));
}

/* ==========================================================================
   Regional bulk — Vesal
   ========================================================================== */

function mobile_regional_gate(array $me): void {
    mobile_require_menu($me, 'regional_bulk');
    mobile_require_permission($me, Permissions::MESSAGES_SEND);
    if (!regional_bulk_configured()) mobile_fail(503, ApiResponse::CODE_SERVICE_UNAVAILABLE, 'ارسال منطقه‌ای فعال نیست.');
}

function mobile_regional_criteria(array $body): array {
    $in = [];
    foreach (['kind', 'sim', 'operator', 'prefix', 'province_code', 'city_code', 'postal_code'] as $k) {
        if (isset($body[$k]) && is_scalar($body[$k])) $in[$k] = (string)$body[$k];
    }
    $c = regional_bulk_criteria($in);
    if (!$c['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$c['error']);
    return $c['criteria'];
}

const MOBILE_REGIONAL_STATUS_FA = ['draft' => 'پیش‌نویس', 'priced' => 'آماده‌ی تأیید', 'confirmed' => 'تأییدشده', 'sending' => 'در حال ارسال', 'done' => 'پایان‌یافته', 'failed' => 'ناموفق', 'cancelled' => 'لغوشده'];

function mobile_regional_payload(array $r): array {
    $c = json_decode((string)$r['criteria_json'], true) ?: [];
    $kindFa = ['province' => 'استان', 'city' => 'شهر', 'postal' => 'کد پستی', 'prefix' => 'پیش‌شماره'][$c['kind'] ?? ''] ?? '';
    return [
        'id' => (int)$r['id'],
        'status' => (string)$r['status'],
        'status_label' => MOBILE_REGIONAL_STATUS_FA[$r['status']] ?? (string)$r['status'],
        'target' => trim($kindFa . ' ' . (string)($c['postal_code'] ?? $c['prefix'] ?? '')) . ' · ' . (($c['operator'] ?? 'MCI') === 'MTN' ? 'ایرانسل' : 'همراه اول'),
        'originator' => (string)$r['originator'],
        'text' => (string)$r['content'],
        'count' => $r['estimated_count'] !== null ? (int)$r['estimated_count'] : null,
        'price' => $r['charged_credits'] !== null ? (int)$r['charged_credits'] : regional_bulk_credits_for_price((float)($r['vesal_price'] ?? 0)),
        'sent' => $r['total_sent'] !== null ? (int)$r['total_sent'] : null,
        'delivered' => $r['total_delivered'] !== null ? (int)$r['total_delivered'] : null,
        'error' => $r['error'] !== null ? (string)$r['error'] : null,
        'created_fa' => jdate_from_utc((string)$r['created_at']),
        'can_confirm' => $r['status'] === 'priced',
        'can_cancel' => in_array($r['status'], ['draft', 'priced'], true),
    ];
}

function mobile_regional_list(array $me): array {
    $sql = 'SELECT * FROM ellsms_regional_bulk_requests';
    $args = [];
    if (!mobile_is_admin($me)) { $sql .= ' WHERE user_id = ?'; $args[] = (int)$me['id']; }
    $st = db()->prepare($sql . ' ORDER BY id DESC LIMIT 30');
    $st->execute($args);
    return array_map('mobile_regional_payload', $st->fetchAll());
}

function mobile_handle_regional_meta(array $ctx, array $params): void {
    mobile_regional_gate($ctx['me']);
    $provinces = regional_bulk_provinces();
    mobile_ok(['provinces' => is_array($provinces) ? $provinces : [], 'provinces_error' => is_string($provinces) ? $provinces : null,
        'requests' => mobile_regional_list($ctx['me'])]);
}

function mobile_handle_regional_cities(array $ctx, array $params): void {
    mobile_regional_gate($ctx['me']);
    $cities = regional_bulk_cities((int)$params['code']);
    if (is_string($cities)) mobile_fail(502, ApiResponse::CODE_SERVICE_UNAVAILABLE, $cities);
    mobile_ok(['cities' => $cities]);
}

function mobile_handle_regional_count(array $ctx, array $params): void {
    mobile_regional_gate($ctx['me']);
    $n = regional_bulk_count(mobile_regional_criteria($ctx['body']));
    if (!$n['ok']) mobile_fail(502, ApiResponse::CODE_SERVICE_UNAVAILABLE, (string)$n['error']);
    mobile_ok(['count' => (int)$n['count']]);
}

function mobile_handle_regional_create(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_regional_gate($me);
    $b = $ctx['body'];
    $text = optout_suffix_maybe(sms_text_from_form($b['text'] ?? ''), optout_suffix_for_user((int)$me['id']));
    $count = isset($b['count']) && (int)$b['count'] > 0 ? (int)$b['count'] : null;
    $r = regional_bulk_create($me, mobile_regional_criteria($b), mobile_str($b, 'originator', 30), $text, null, $count);
    if (!$r['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    audit((int)$me['id'], 'mobile.regional.create', '#' . (int)($r['id'] ?? 0));
    $row = regional_bulk_find((int)$r['id'], $me);
    mobile_ok($row ? mobile_regional_payload($row) : ['id' => (int)$r['id']], [], 201);
}

function mobile_handle_regional_confirm(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_regional_gate($me);
    $r = regional_bulk_confirm($me, (int)$params['id']);
    if (!$r['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    audit((int)$me['id'], 'mobile.regional.confirm', '#' . (int)$params['id']);
    mobile_ok(['status' => 'confirmed', 'message' => 'درخواست تأیید شد و ارسال آن آغاز می‌شود.']);
}

function mobile_handle_regional_cancel(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_regional_gate($me);
    if (!regional_bulk_cancel($me, (int)$params['id'])) mobile_fail(409, ApiResponse::CODE_CONFLICT, 'این درخواست قابل لغو نیست.');
    mobile_ok(['status' => 'cancelled']);
}

/* ==========================================================================
   LBA — simple send on an area drawn on the map
   ========================================================================== */

function mobile_lba_gate(array $me): void {
    mobile_require_menu($me, 'lba');
    mobile_require_permission($me, Permissions::MESSAGES_SEND);
    if (!lba_tables_ready() || !lba_menu_visible($me)) mobile_fail(503, ApiResponse::CODE_SERVICE_UNAVAILABLE, 'ارسال پیام منطقه‌ای برای حساب شما فعال نیست.');
}

function mobile_lba_payload(array $r, bool $withSegments = false): array {
    $state = $r['provider_status'] !== null ? (int)$r['provider_status'] : null;
    $p = [
        'id' => (int)$r['id'],
        'title' => (string)$r['title'],
        'kind' => (string)$r['kind'],
        'kind_label' => LBA_KINDS[$r['kind']][0] ?? (string)$r['kind'],
        'originator' => (string)$r['originator'],
        'status' => (string)$r['status'],
        'status_label' => lba_request_status_label($r),
        'total' => $r['total_count'] !== null ? (int)$r['total_count'] : null,
        'error' => $r['error'] !== null ? (string)$r['error'] : null,
        'created_fa' => jdate_from_utc((string)$r['created_at']),
        'can_send' => $r['status'] === 'ready' && $state === 0 && (int)$r['is_periodic'] === 0 && $r['kind'] === 'simple',
        'simple' => $r['kind'] === 'simple',
    ];
    if ($withSegments) {
        $ops = [];
        foreach (lba_request_segments($r) as $seg) {
            $op = (int)$seg['operator'];
            $ops[$op] ??= ['operator' => $op, 'name' => LBA_OPERATORS[$op] ?? (string)$op, 'count' => 0];
            $ops[$op]['count'] += (int)$seg['count'];
        }
        $p['operators'] = array_values($ops);
        $p['sends'] = array_map(static fn(array $s): array => [
            'id' => (int)$s['id'], 'status' => (string)$s['status'], 'status_label' => lba_send_status_label((string)$s['status']),
            'recipients' => (int)$s['recipient_count'], 'cost' => (int)($s['charged_credits'] ?? $s['reserved_credits'] ?? 0),
            'body' => (string)$s['body'], 'at' => jdate_from_utc((string)$s['created_at']),
        ], lba_request_sends((int)$r['id']));
    }
    return $p;
}

function mobile_handle_lba_meta(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_lba_gate($me);
    $lines = array_map(static fn(array $o): array => [
        'number' => $o['number'], 'label' => $o['label'],
        'price_fa_part' => (int)($o['gateway']['price_fa_part'] ?? 0), 'price_en_part' => (int)($o['gateway']['price_en_part'] ?? 0),
    ], lba_originators_for($me));
    mobile_ok([
        'lines' => $lines,
        'operators' => array_map(static fn($k, $v): array => ['id' => $k, 'name' => $v], array_keys(LBA_OPERATORS), LBA_OPERATORS),
        'residence_states' => array_map(static fn($k, $v): array => ['id' => $k, 'name' => $v], array_keys(LBA_RESIDENCE_STATES), LBA_RESIDENCE_STATES),
        'tile_url' => lba_map_tile_url(),
        'requests' => array_map(static fn(array $r): array => mobile_lba_payload($r), lba_requests_list($me, 30)),
        'max_hours' => 11,
    ]);
}

/**
 * POST /lba/requests — {originator, title, operators[], start, end ("1404/08/10 10:00"), polygons
 * ([[[lon, lat], …]] — one or more rings), from_age, to_age, gender[], residence_state}.
 */
function mobile_handle_lba_create(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_lba_gate($me);
    $b = $ctx['body'];
    $in = [
        'title' => mobile_str($b, 'title', 150),
        'operators' => is_array($b['operators'] ?? null) ? $b['operators'] : [],
        'start' => mobile_str($b, 'start', 25),
        'end' => mobile_str($b, 'end', 25),
        'polygons' => json_encode($b['polygons'] ?? []),
        'from_age' => isset($b['from_age']) ? (string)$b['from_age'] : '',
        'to_age' => isset($b['to_age']) ? (string)$b['to_age'] : '',
        'gender' => is_array($b['gender'] ?? null) ? $b['gender'] : [],
        'residence_state' => isset($b['residence_state']) ? (string)$b['residence_state'] : '',
    ];
    $r = lba_request_create($me, mobile_str($b, 'originator', 30), 'simple', $in);
    if (!$r['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    audit((int)$me['id'], 'mobile.lba.request', '#' . (int)$r['id']);
    $row = lba_find('request', (int)$r['id'], $me);
    mobile_ok(($row ? mobile_lba_payload($row, true) : ['id' => (int)$r['id']]) + ['warnings' => $r['warnings'] ?? []], [], 201);
}

/** GET /lba/requests/{id} — asks the provider for the audience while it is being built. */
function mobile_handle_lba_get(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_lba_gate($me);
    $row = lba_find('request', (int)$params['id'], $me);
    if ($row === null || $row['status'] === 'deleted') mobile_fail(404, ApiResponse::CODE_NOT_FOUND, 'درخواست پیدا نشد.');
    if ($row['status'] === 'pending' && (empty($row['last_refreshed_at']) || time() - strtotime((string)$row['last_refreshed_at']) > 20)) {
        lba_request_refresh((int)$row['id']);
        $row = lba_find('request', (int)$row['id'], $me) ?? $row;
    }
    mobile_ok(mobile_lba_payload($row, true));
}

/** POST /lba/requests/{id}/send — {operator, body, send_at?}: every recipient of that operator. */
function mobile_handle_lba_send(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_lba_gate($me);
    $body = optout_suffix_maybe(sms_text_from_form($ctx['body']['body'] ?? ''), optout_suffix_for_user((int)$me['id']));
    $r = lba_send_simple($me, (int)$params['id'], ['body' => $body, 'operator' => (int)($ctx['body']['operator'] ?? 0), 'send_at' => mobile_str($ctx['body'], 'send_at', 25)]);
    if (!$r['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    mobile_ok(['status' => 'accepted', 'cost' => (int)($r['cost'] ?? 0), 'message' => 'ارسال ثبت شد.'], [], 201);
}

function mobile_handle_lba_delete(array $ctx, array $params): void {
    $me = $ctx['me'];
    mobile_lba_gate($me);
    $r = lba_request_delete($me, (int)$params['id']);
    if (!$r['ok']) mobile_fail(422, ApiResponse::CODE_VALIDATION_FAILED, (string)$r['error']);
    mobile_ok(['status' => 'deleted']);
}
