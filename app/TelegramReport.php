<?php
/**
 * Telegram user-account service — the report over every message and the tariff (docs/telegram-user-service.md).
 *
 * Report: one query layer behind /telegram/report, its CSV, GET /api/v1/telegram/messages and
 * GET /api/v1/telegram/report, so the four never disagree. A customer sees only their own messages
 * (the same scope as the send page); an admin sees everyone's, or one customer's.
 *
 * Tariff: the three prices (text message, message with a file, number check). The defaults are the
 * settings tg_price_text / tg_price_media / tg_price_check; a customer's own price in
 * ellsms_tg_user_settings overrides each one (NULL = the default). Edited on /admin/telegram/tariffs.
 * A campaign or check keeps the price it was created with, so a change affects new ones only.
 *
 * Dates are compared as written: ellsms_tg_* columns hold the app's local time (Asia/Tehran), not UTC.
 */

declare(strict_types=1);

const TG_MESSAGE_STATUSES = ['queued', 'sending', 'sent', 'read', 'failed', 'cancelled'];
const TG_SOURCES = ['panel' => 'پنل', 'api' => 'API'];
const TG_PRICE_FIELDS = ['price_text' => 'پیام متنی', 'price_media' => 'پیام با تصویر/فایل', 'price_check' => 'بررسی هر شماره'];
const TG_PRICE_MAX = 100000000;

/* ==========================================================================
   Report
   ========================================================================== */

/**
 * The WHERE of a report. $filters (each optional): from, to (inclusive 'Y-m-d'), status, kind, source,
 * phone (whole or part of a number), user_id (honoured for admins only).
 *
 * @return array{0:string, 1:list<mixed>} over ellsms_tg_messages m JOIN ellsms_tg_campaigns c
 */
function tg_report_where(array $user, array $filters): array {
    [$owner, $params] = tg_owner_clause($user, 'm.user_id');
    $where = [$owner];
    if (($user['role'] ?? null) === 'admin' && isset($filters['user_id'])) {
        $where[] = 'm.user_id = ?';
        $params[] = (int)$filters['user_id'];
    }
    if (!empty($filters['from'])) {
        $where[] = 'm.created_at >= ?';
        $params[] = $filters['from'] . ' 00:00:00';
    }
    if (!empty($filters['to'])) {
        $where[] = 'm.created_at < ?';
        $params[] = date('Y-m-d', strtotime($filters['to'] . ' +1 day')) . ' 00:00:00';
    }
    foreach (['status' => 'm.status', 'kind' => 'c.kind', 'source' => 'c.source'] as $key => $column) {
        if (($filters[$key] ?? '') !== '') {
            $where[] = "{$column} = ?";
            $params[] = (string)$filters[$key];
        }
    }
    if (($filters['phone'] ?? '') !== '') {
        $full = tg_normalize_phone((string)$filters['phone']);
        $digits = ltrim(preg_replace('/\D/', '', from_persian_digits((string)$filters['phone'])) ?? '', '0');
        if ($full !== null) {
            $where[] = 'm.phone = ?';
            $params[] = $full;
        } elseif ($digits !== '') {
            $where[] = 'm.phone LIKE ?';
            $params[] = '%' . $digits . '%';
        } else {
            $where[] = '1=0'; // text with no digits matches no number, rather than silently every one
        }
    }
    return [implode(' AND ', $where), $params];
}

const TG_REPORT_SUMS = "COUNT(*) AS total,
    COALESCE(SUM(m.status IN ('sent','read')), 0) AS sent,
    COALESCE(SUM(m.status = 'read'), 0) AS read_count,
    COALESCE(SUM(m.status = 'failed'), 0) AS failed,
    COALESCE(SUM(m.status IN ('queued','sending')), 0) AS pending,
    COALESCE(SUM(m.status = 'cancelled'), 0) AS cancelled,
    COALESCE(SUM(m.cost), 0) AS cost";

/** 'sent' counts every message that went out, the read ones included. */
function tg_report_sums_row(array $row): array {
    $out = [];
    foreach (['total', 'sent', 'read_count', 'failed', 'pending', 'cancelled', 'cost'] as $key) {
        $out[$key === 'read_count' ? 'read' : $key] = (int)$row[$key];
    }
    return $out;
}

/** @return array{total:int, sent:int, read:int, failed:int, pending:int, cancelled:int, cost:int} */
function tg_report_summary(array $user, array $filters): array {
    [$where, $params] = tg_report_where($user, $filters);
    $st = db()->prepare('SELECT ' . TG_REPORT_SUMS . " FROM ellsms_tg_messages m JOIN ellsms_tg_campaigns c ON c.id = m.campaign_id WHERE {$where}");
    $st->execute($params);
    return tg_report_sums_row($st->fetch());
}

/** The summary per day, newest first. @return list<array> each with 'date' ('Y-m-d') */
function tg_report_by_day(array $user, array $filters, int $limit = 366): array {
    [$where, $params] = tg_report_where($user, $filters);
    $st = db()->prepare('SELECT DATE(m.created_at) AS day, ' . TG_REPORT_SUMS . " FROM ellsms_tg_messages m JOIN ellsms_tg_campaigns c ON c.id = m.campaign_id
                         WHERE {$where} GROUP BY DATE(m.created_at) ORDER BY day DESC LIMIT " . $limit);
    $st->execute($params);
    return array_map(static fn(array $r): array => ['date' => (string)$r['day']] + tg_report_sums_row($r), $st->fetchAll());
}

/** The summary per customer, largest first (the admin's report). @return list<array> each with 'user_id' */
function tg_report_by_user(array $user, array $filters, int $limit = 100): array {
    [$where, $params] = tg_report_where($user, $filters);
    $st = db()->prepare('SELECT m.user_id, ' . TG_REPORT_SUMS . " FROM ellsms_tg_messages m JOIN ellsms_tg_campaigns c ON c.id = m.campaign_id
                         WHERE {$where} GROUP BY m.user_id ORDER BY total DESC, m.user_id LIMIT " . $limit);
    $st->execute($params);
    return array_map(static fn(array $r): array => ['user_id' => (int)$r['user_id']] + tg_report_sums_row($r), $st->fetchAll());
}

/** Number checks finished in the same days (only from, to and user_id apply). @return array{checked:int, found:int, cost:int} */
function tg_report_lookups(array $user, array $filters): array {
    [$owner, $params] = tg_owner_clause($user, 'i.user_id');
    $where = [$owner, "i.status IN ('found','not_found')"];
    if (($user['role'] ?? null) === 'admin' && isset($filters['user_id'])) {
        $where[] = 'i.user_id = ?';
        $params[] = (int)$filters['user_id'];
    }
    if (!empty($filters['from'])) {
        $where[] = 'i.checked_at >= ?';
        $params[] = $filters['from'] . ' 00:00:00';
    }
    if (!empty($filters['to'])) {
        $where[] = 'i.checked_at < ?';
        $params[] = date('Y-m-d', strtotime($filters['to'] . ' +1 day')) . ' 00:00:00';
    }
    $st = db()->prepare("SELECT COUNT(*) AS checked, COALESCE(SUM(i.status = 'found'), 0) AS found, COALESCE(SUM(IF(i.charged = 1, j.price_each, 0)), 0) AS cost
                         FROM ellsms_tg_lookup_items i JOIN ellsms_tg_lookup_jobs j ON j.id = i.job_id WHERE " . implode(' AND ', $where));
    $st->execute($params);
    return array_map('intval', $st->fetch());
}

/**
 * Messages, newest first, with their campaign's kind, source, text and attachment and the sending
 * account's number. $beforeId > 0 continues after that message (the API's cursor and the CSV).
 */
function tg_report_messages(array $user, array $filters, int $limit, int $offset = 0, int $beforeId = 0): array {
    [$where, $params] = tg_report_where($user, $filters);
    if ($beforeId > 0) {
        $where .= ' AND m.id < ?';
        $params[] = $beforeId;
    }
    $st = db()->prepare("SELECT m.*, c.kind, c.source, c.title, c.content, c.media_name, a.phone AS account_phone
                         FROM ellsms_tg_messages m JOIN ellsms_tg_campaigns c ON c.id = m.campaign_id
                         LEFT JOIN ellsms_tg_accounts a ON a.id = m.account_id
                         WHERE {$where} ORDER BY m.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset));
    $st->execute($params);
    return $st->fetchAll();
}

/** Every message of a report, read in chunks so a long report never sits in memory at once. */
function tg_report_each(array $user, array $filters, int $chunk = 2000): Generator {
    $before = 0;
    do {
        $rows = tg_report_messages($user, $filters, $chunk, 0, $before);
        foreach ($rows as $row) yield $row;
        $before = $rows ? (int)end($rows)['id'] : 0;
    } while (count($rows) === $chunk);
}

/* ==========================================================================
   Tariff
   ========================================================================== */

/**
 * One posted price: a whole number of rials, Persian digits and thousands separators accepted.
 * @return int|null|false the price, null when left blank, false when it is not a valid price
 */
function tg_price_parse(string $raw): int|null|false {
    $raw = str_replace([',', '٬', '،', ' '], '', trim(from_persian_digits($raw)));
    if ($raw === '') return null;
    if (preg_match('/^\d{1,9}$/', $raw) !== 1 || (int)$raw > TG_PRICE_MAX) return false;
    return (int)$raw;
}

/**
 * Reads the three price fields of a form. @return array{ok:bool, prices?:array<string,?int>, error?:string}
 */
function tg_prices_from_input(array $input): array {
    $prices = [];
    foreach (TG_PRICE_FIELDS as $field => $label) {
        $price = tg_price_parse((string)($input[$field] ?? ''));
        if ($price === false) {
            return ['ok' => false, 'error' => 'قیمت «' . $label . '» باید یک عدد صحیح به ریال (صفر تا ' . to_persian_digits(number_format(TG_PRICE_MAX)) . ') باشد.'];
        }
        $prices[$field] = $price;
    }
    return ['ok' => true, 'prices' => $prices];
}

function tg_prices_audit_text(array $prices): string {
    return implode(' ', array_map(static fn(string $f): string => $f . '=' . ($prices[$f] ?? 'default'), array_keys(TG_PRICE_FIELDS)));
}

/** Sets the default tariff; every price is required. @return array{ok:bool, error?:string} */
function tg_tariff_save_defaults(array $prices, int $actorId): array {
    foreach (TG_PRICE_FIELDS as $field => $label) {
        if (!is_int($prices[$field] ?? null)) return ['ok' => false, 'error' => 'قیمت پیش‌فرض «' . $label . '» را وارد کنید (برای رایگان، صفر).'];
    }
    foreach (array_keys(TG_PRICE_FIELDS) as $field) set_setting('tg_' . $field, (string)$prices[$field]);
    audit($actorId, 'telegram.tariff.default', tg_prices_audit_text($prices));
    return ['ok' => true];
}

/**
 * Sets one customer's own prices (null = the default). Only the prices change: the customer's switch
 * and limits stay as they are, and a customer without a settings row stays switched off.
 */
function tg_tariff_save_user(int $userId, array $prices, int $actorId): void {
    db()->prepare('INSERT INTO ellsms_tg_user_settings (user_id, enabled, price_text, price_media, price_check, updated_by, updated_at) VALUES (?,0,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE price_text = VALUES(price_text), price_media = VALUES(price_media), price_check = VALUES(price_check),
                     updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)')
        ->execute([$userId, $prices['price_text'] ?? null, $prices['price_media'] ?? null, $prices['price_check'] ?? null, $actorId, tg_now()]);
    audit($actorId, 'telegram.tariff.user', 'user=' . $userId . ' ' . tg_prices_audit_text($prices));
}

/** Customers with at least one price of their own. */
function tg_tariff_custom_rows(): array {
    return db()->query('SELECT user_id, enabled, price_text, price_media, price_check, updated_by, updated_at FROM ellsms_tg_user_settings
                        WHERE price_text IS NOT NULL OR price_media IS NOT NULL OR price_check IS NOT NULL
                        ORDER BY updated_at DESC, user_id LIMIT 1000')->fetchAll();
}
