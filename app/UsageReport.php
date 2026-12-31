<?php
/**
 * ELLSMS — «ریز مصرف» (docs/usage.md): what an account spent its credit on in one Jalali month, per
 * service (SMS, Telegram, numbers, voice, …), and that month's ins and outs of the balance.
 *
 * Read from the wallet ledger (ellsms_wallet_transactions) only, so the figures always agree with
 * «تاریخچه مالی» and «صورت‌حساب ماهانه». A month starts from zero by itself: it is the ledger between
 * its first and last Tehran day. Past months stay available; a closed month's summary is kept in
 * ellsms_usage_months (db/migrations/2027_01_10_usage_months.sql) once computed, because a large
 * account's ledger has a row per bulk message.
 *
 * To add a service: a line in usage_services() and its reference types in usage_sources().
 */

declare(strict_types=1);

require_once __DIR__ . '/FinancialLog.php';
require_once __DIR__ . '/Statement.php';

/**
 * Service key => [label, icon, unit, colour]. The order is the display and stacking order; the colours
 * are a colour-blind-checked sequence for that order, so keep a service's colour when adding another.
 * A service the account neither has nor used in the month is not shown (public/usage.php).
 */
function usage_services(): array {
    return [
        'sms'      => ['پیامک',         'message', 'پیامک',  '#257de0'],
        'telegram' => ['تلگرام',        'send',    'پیام',   '#f47230'],
        'whatsapp' => ['واتس‌اپ',        'message', 'پیام',   '#00b894'],
        'number'   => ['خرید و تمدید شماره', 'phone', 'شماره', '#f2a600'],
        'voice'    => ['پیام صوتی',      'speaker', 'تماس',   '#ee7fac'],
        'ai'       => ['هوش مصنوعی',     'spark',   'پاسخ',   '#008a17'],
        'bale'     => ['پیام‌رسان بله',   'message', 'پیام',   '#6a4ce2'],
    ];
}

/**
 * Source key => [service, label, unit]. A source is a ledger reference_type, or a type for numbers.
 * unit null: the ledger does not say how many. A source counts towards its service's own total only
 * when both have the same unit (checking a number on Telegram is not a Telegram message).
 */
function usage_sources(): array {
    return [
        'bulk_job'          => ['sms', 'ارسال گروهی و نظیر به نظیر', 'پیامک'],
        'direct_send'       => ['sms', 'ارسال مستقیم', 'پیامک'],
        'direct_send_queue' => ['sms', 'ارسال مستقیم (از صف)', 'پیامک'],
        'api_dispatch'      => ['sms', 'ارسال با API', 'پیامک'],
        'schedule'          => ['sms', 'ارسال زمان‌بندی‌شده', 'پیامک'],
        'import_job'        => ['sms', 'ارسال از فایل', 'پیامک'],
        'autoreply'         => ['sms', 'منشی پیامک', 'پیامک'],
        'ai_secretary'      => ['sms', 'پیامک‌های منشی هوشمند', 'پیامک'],
        'ai_manual'         => ['sms', 'پاسخ اپراتور در منشی هوشمند', 'پیامک'],
        'ai_outreach'       => ['sms', 'پیام اول منشی هوشمند', 'پیامک'],
        'shared_otp'        => ['sms', 'کد تایید اشتراکی', 'پیامک'],
        'shared_service'    => ['sms', 'ارسال با خط اشتراکی', 'پیامک'],
        'regional_bulk'     => ['sms', 'ارسال منطقه‌ای', 'پیامک'],
        'lba_send'          => ['sms', 'ارسال پیام منطقه‌ای (LBA)', null],
        'line_optout'       => ['sms', 'تأیید لغو / دریافت مجدد پیامک', 'پیامک'],
        'low_credit_alert'  => ['sms', 'هشدار اعتبار کم', 'پیامک'],
        'login_code'        => ['sms', 'کد ورود به پنل', 'پیامک'],
        'sms_refund'        => ['sms', 'برگشت هزینه‌ی ارسال‌های تکی و API', null],
        'sms_other'         => ['sms', 'سایر ارسال‌ها', 'پیامک'],
        'telegram_campaign' => ['telegram', 'ارسال با تلگرام', 'پیام'],
        'telegram_lookup'   => ['telegram', 'بررسی شماره در تلگرام', 'بررسی'],
        'whatsapp'          => ['whatsapp', 'ارسال با واتس‌اپ', 'پیام'],
        'number_purchase'   => ['number', 'خرید شماره', 'شماره'],
        'number_renewal'    => ['number', 'تمدید شماره', 'تمدید'],
        'number_refund'     => ['number', 'بازگشت وجه خرید شماره', null],
        'voice_message'     => ['voice', 'تماس پاسخ‌داده‌شده', 'تماس'],
        'voice_tts'         => ['voice', 'ساخت فایل صوتی از متن', 'فایل'],
        'ai_usage'          => ['ai', 'پاسخ هوش مصنوعی', 'پاسخ'],
        'bale'              => ['bale', 'ارسال با بله', 'پیام'],
    ];
}

/**
 * Pure: the source a ledger row belongs to, or null when it is not usage (credit bought, transfers,
 * admin adjustments, an invoice refunded, returned reservations, …).
 */
function usage_source(string $type, string $referenceType, string $channel = ''): ?string {
    switch ($type) {
        case 'sms_debit':
            if ($channel === 'bale' || $referenceType === 'bale_send') return 'bale';
            if ($referenceType === 'whatsapp_campaign') return 'whatsapp';
            return isset(usage_sources()[$referenceType]) ? $referenceType : 'sms_other';
        case 'delivery_refund':
            return $referenceType === 'bulk_item' ? 'bulk_job' : 'sms_refund';
        case 'refund':
            return ['api_dispatch' => 'api_dispatch', 'bale_send' => 'bale'][$referenceType] ?? null;
        case 'ai_debit':
            return 'ai_usage';
        case 'number_purchase':
        case 'number_renewal':
        case 'number_refund':
            return $type;
    }
    return null;
}

/**
 * One month's usage in a single pass over its ledger rows.
 *
 * services: key => [count, charged, refunded, net, sources => key => [count, charged, refunded]], in
 * display order, used ones only. days: day of month => [service => charged]. in / out: every increase
 * and decrease of the balance, returned reservations left out (they are not income).
 *
 * @return array{range:array, services:array, charged:int, refunded:int, net:int, in:int, out:int, days:array}
 */
function usage_month(int $userId, int $jy, int $jm): array {
    $range = statement_month_range($jy, $jm);
    // Tehran's offset in mid-month: a day's boundary could only be an hour off around the clock
    // changes that ended in 1401; the month's own bounds and totals are always exact.
    $offset = (new DateTimeImmutable($range['from'] . ' +14 days', new DateTimeZone('Asia/Tehran')))->getOffset();
    $firstDay = (new DateTimeImmutable($range['from']))->getTimestamp();
    // The per-message rows of bulk and Telegram sends say nothing in metadata, and are most of the ledger.
    $plain = "reference_type IN ('bulk_job','telegram_campaign','telegram_lookup','whatsapp_campaign','line_optout') OR metadata IS NULL OR metadata = '[]' OR NOT JSON_VALID(metadata)";
    $st = db()->prepare("SELECT DATE(created_at + INTERVAL ? SECOND) d, type, reference_type,
               CASE WHEN {$plain} THEN '' ELSE COALESCE(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.channel')), '') END channel,
               SUM(CASE WHEN amount >= 0 THEN 0 WHEN {$plain} THEN 1
                        ELSE CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.sent')), JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.answered')),
                                      JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.messages')), '1') AS SIGNED) END) n,
               SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END) amount_out,
               SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) amount_in
        FROM ellsms_wallet_transactions
        WHERE user_id = ? AND created_at >= ? AND created_at < ? AND type <> 'reservation_release'
        GROUP BY d, type, reference_type, channel");
    $st->execute([$offset, $userId, $range['from_utc'], $range['to_utc']]);

    $catalog = usage_sources();
    $found = $days = [];
    $in = $out = 0;
    foreach ($st->fetchAll() as $row) {
        $charged = (int)$row['amount_out'];
        $refunded = (int)$row['amount_in'];
        $in += $refunded;
        $out += $charged;
        $source = usage_source((string)$row['type'], (string)$row['reference_type'], (string)$row['channel']);
        if ($source === null) continue;
        $service = $catalog[$source][0];
        $s = $found[$service][$source] ?? ['count' => 0, 'charged' => 0, 'refunded' => 0];
        $found[$service][$source] = ['count' => $s['count'] + (int)$row['n'], 'charged' => $s['charged'] + $charged, 'refunded' => $s['refunded'] + $refunded];
        if ($charged > 0) {
            $day = intdiv((new DateTimeImmutable((string)$row['d']))->getTimestamp() - $firstDay, 86400) + 1;
            $day = max(1, min((int)$range['days'], $day));
            $days[$day][$service] = ($days[$day][$service] ?? 0) + $charged;
        }
    }
    ksort($days);

    $services = [];
    foreach (usage_services() as $key => [, , $unit]) {
        if (!isset($found[$key])) continue;
        $sources = $found[$key];
        uasort($sources, static fn(array $a, array $b): int => $b['charged'] <=> $a['charged']);
        $service = ['count' => 0, 'charged' => 0, 'refunded' => 0];
        foreach ($sources as $sourceKey => $s) {
            if ($catalog[$sourceKey][2] === $unit) $service['count'] += $s['count'];
            $service['charged'] += $s['charged'];
            $service['refunded'] += $s['refunded'];
        }
        $services[$key] = $service + ['net' => $service['charged'] - $service['refunded'], 'sources' => $sources];
    }
    $charged = array_sum(array_column($services, 'charged'));
    $refunded = array_sum(array_column($services, 'refunded'));
    return ['range' => $range, 'services' => $services, 'charged' => $charged, 'refunded' => $refunded, 'net' => $charged - $refunded,
            'in' => $in, 'out' => $out, 'days' => $days];
}

/** Pure: what the archive keeps of a month (usage_month()): per service count and net, and the totals. */
function usage_summary(array $month): array {
    return [
        'services' => array_map(static fn(array $s): array => ['count' => $s['count'], 'net' => $s['net']], $month['services']),
        'net' => $month['net'], 'in' => $month['in'], 'out' => $month['out'],
    ];
}

/** Whether ellsms_usage_months exists (the migration may not be applied yet). */
function usage_months_available(): bool {
    static $available = null;
    if ($available === null) {
        try {
            db()->query('SELECT 1 FROM ellsms_usage_months LIMIT 0');
            $available = true;
        } catch (PDOException) {
            $available = false;
        }
    }
    return $available;
}

/**
 * The account's months, newest first: the current one and up to $months - 1 before it, none older than
 * its first ledger entry. Closed months come from ellsms_usage_months, or are computed and kept there.
 * The ledger is append-only and dated by the database, so a month is final once it is over; a day's
 * grace covers transactions still open at midnight.
 *
 * @return list<array{jy:int, jm:int, label:string, in_progress:bool, services:array, net:int, in:int, out:int}>
 */
function usage_history(int $userId, DateTimeImmutable $now, int $months = 12): array {
    $first = usage_first_month($userId);
    if ($first === null) return [];
    $kept = [];
    if (usage_months_available()) {
        $st = db()->prepare('SELECT jyear, jmonth, summary FROM ellsms_usage_months WHERE user_id = ?');
        $st->execute([$userId]);
        foreach ($st->fetchAll() as $row) {
            $summary = json_decode((string)$row['summary'], true);
            if (is_array($summary)) $kept[$row['jyear'] . '-' . $row['jmonth']] = $summary;
        }
    }
    $finalBefore = $now->modify('-1 day')->format('Y-m-d H:i:s');
    $out = [];
    for ($i = 0; $i < $months; $i++) {
        [$jy, $jm] = statement_jalali_month($now, -$i);
        if ($jy * 12 + $jm < $first[0] * 12 + $first[1]) break;
        $summary = $kept["{$jy}-{$jm}"] ?? null;
        $range = statement_month_range($jy, $jm);
        if ($summary === null) {
            $summary = usage_summary(usage_month($userId, $jy, $jm));
            if ($range['to_utc'] <= $finalBefore && usage_months_available()) {
                db()->prepare('INSERT INTO ellsms_usage_months (user_id, jyear, jmonth, summary) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE summary = VALUES(summary)')
                    ->execute([$userId, $jy, $jm, json_encode($summary)]);
            }
        }
        $out[] = ['jy' => $jy, 'jm' => $jm, 'label' => $range['label'], 'in_progress' => $i === 0] + $summary;
    }
    return $out;
}

/** The Jalali [year, month] of the account's first ledger entry, or null when it has none. */
function usage_first_month(int $userId): ?array {
    $st = db()->prepare('SELECT MIN(created_at) FROM ellsms_wallet_transactions WHERE user_id = ?');
    $st->execute([$userId]);
    $at = $st->fetchColumn();
    return $at ? statement_jalali_month(new DateTimeImmutable((string)$at, new DateTimeZone('UTC'))) : null;
}

/** Pure: the month asked for (Jalali y, m), or the current one; never one to come. @return array{0:int, 1:int} */
function usage_requested_month(array $get, DateTimeImmutable $now): array {
    $y = (int)from_persian_digits((string)($get['y'] ?? ''));
    $m = (int)from_persian_digits((string)($get['m'] ?? ''));
    [$cy, $cm] = statement_jalali_month($now);
    return $y >= 1390 && $m >= 1 && $m <= 12 && $y * 12 + $m <= $cy * 12 + $cm ? [$y, $m] : [$cy, $cm];
}

/**
 * The WHERE clause of a month's money movements: the ledger without returned reservations. A send holds
 * its worst-case cost first (no ledger row) and the release only gives back what it did not spend, so
 * neither is money moving in; usage_movements() puts the balance after it on the send's own row.
 *
 * @return array{0:string, 1:list<int|string>}
 */
function usage_movements_where(int $userId, array $range, string $direction): array {
    [$where, $params] = financial_log_where(financial_log_filters(['direction' => $direction], $userId, $range['from'], $range['to']));
    return [$where . " AND t.type <> 'reservation_release'", $params];
}

/**
 * Sends charged with one ledger row per message, shown as one row each: ledger reference_type => what
 * the messages are called. (Refunds of single messages are not here: each is its own movement.)
 */
const USAGE_GROUPED_SENDS = ['bulk_job' => 'پیامک', 'telegram_campaign' => 'پیام تلگرام', 'telegram_lookup' => 'شماره‌ی بررسی‌شده', 'whatsapp_campaign' => 'پیام واتس‌اپ'];

/** SQL: whether ledger row t belongs to one of USAGE_GROUPED_SENDS. */
function usage_grouped_sql(): string {
    return "t.reference_type IN ('" . implode("','", array_keys(USAGE_GROUPED_SENDS)) . "')";
}

/**
 * What a month's movements consist of: its grouped sends, each summed over this month only (a send
 * still running at midnight of the 1st has a part in both), and how many other rows there are.
 *
 * Bounded by the month, unlike financial_log_page_ids(), which walks the ledger backwards and is slow
 * for a page made of many large sends.
 *
 * @return array{count:int, sends:array<int, array{n:int, amount:int}>} sends by the id of their newest row
 */
function usage_movements_index(string $where, array $params): array {
    $grouped = usage_grouped_sql();
    // One pass: a line per grouped send, and one for all the other rows together.
    $st = db()->prepare("SELECT IF({$grouped}, t.reference_type, '') send, IF({$grouped}, t.reference_id, '') send_id, MAX(t.id) id, COUNT(*) n, SUM(t.amount) amount
                         FROM ellsms_wallet_transactions t{$where} GROUP BY send, send_id");
    $st->execute($params);
    $sends = [];
    $others = 0;
    foreach ($st->fetchAll() as $r) {
        if ($r['send'] === '') $others = (int)$r['n'];
        else $sends[(int)$r['id']] = ['n' => (int)$r['n'], 'amount' => (int)$r['amount']];
    }
    return ['count' => count($sends) + $others, 'sends' => $sends];
}

/**
 * One page of a month's movements, newest first. A grouped send's row carries its month's total and
 * 'messages' (how many). A charge taken from a reservation shows the balance once the rest of the
 * reservation came back.
 */
function usage_movements(string $where, array $params, array $index, int $limit, int $offset): array {
    $ids = array_keys($index['sends']);
    if ($index['count'] > count($ids)) {
        $st = db()->prepare("SELECT t.id FROM ellsms_wallet_transactions t{$where} AND NOT " . usage_grouped_sql() . ' ORDER BY t.id DESC LIMIT ' . ($limit + $offset));
        $st->execute($params);
        $ids = array_merge($ids, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    }
    rsort($ids);
    $ids = array_slice($ids, $offset, $limit);
    if ($ids === []) return [];
    $st = db()->prepare('SELECT ' . FINANCIAL_LOG_COLUMNS . ' FROM ellsms_wallet_transactions t WHERE t.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY t.id DESC');
    $st->execute($ids);
    $rows = $st->fetchAll();

    $releases = [];
    foreach ($rows as $i => &$r) {
        $send = $index['sends'][(int)$r['id']] ?? null;
        if ($send !== null) {
            $r['amount'] = $send['amount'];
            $r['messages'] = $send['n'];
            $r['metadata'] = json_encode($r['reference_type'] === 'bulk_job' ? ['bulk_group' => true] : []);
        }
        if ($r['type'] === 'sms_debit') $releases['release:' . $r['reference_type'] . ':' . $r['reference_id']][] = $i;
    }
    unset($r);
    if ($releases !== []) {
        // By the release row's unique idempotency key (wallet_release_reservation()).
        $st = db()->prepare('SELECT idempotency_key, balance_after FROM ellsms_wallet_transactions WHERE idempotency_key IN ('
            . implode(',', array_fill(0, count($releases), '?')) . ')');
        $st->execute(array_keys($releases));
        foreach ($st->fetchAll() as $release) {
            foreach ($releases[$release['idempotency_key']] ?? [] as $i) $rows[$i]['balance_after'] = (int)$release['balance_after'];
        }
    }
    return $rows;
}
