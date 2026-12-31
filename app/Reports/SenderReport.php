<?php
/**
 * ELLSMS — «گزارش شماره‌های فرستنده» (public/sender-report.php): how much every sender line, or every
 * customer and each of its lines, sent in a date range — messages, SMS parts, per mobile operator
 * (همراه اول، ایرانسل، رایتل، …), per outgoing SMS gateway and per status.
 *
 * It never counts the message tables. Everything comes from ellsms_operator_report_daily, which
 * report-summary-worker keeps up to date (app/Reports/OperatorReport.php); a day the worker has not
 * built yet is left out and the page says so. On top of that the answer is kept in a file:
 *   - one dataset per viewer scope and date range, holding every (user, line, operator, gateway, status)
 *     group. Switching between lines and customers, opening a line, a customer or a gateway, sorting and
 *     the CSV are all worked out from it, so those clicks run no report query at all;
 *   - one small dataset per opened line / customer for the per-day part.
 * A file is served as it is for SENDER_REPORT_CACHE_SECONDS. After that only the (tiny) list of built days
 * is read: when no day of the range was rebuilt since, the same file is good again.
 */

declare(strict_types=1);

require_once __DIR__ . '/OperatorReport.php';
require_once __DIR__ . '/StatusReport.php';         // periods, Latin digits
require_once __DIR__ . '/CustomerMessageCounts.php'; // customer names

/** The longest range, in days (the summary's own backfill horizon). */
const SENDER_REPORT_MAX_DAYS = 400;
/** A cached file no request asked about for this long is deleted. */
const SENDER_REPORT_CACHE_KEEP_SECONDS = 86400;
/** Raise it whenever the shape of the cached data changes. */
const SENDER_REPORT_CACHE_VERSION = 1;
/** While a day of the range is still being built, look again this soon. */
const SENDER_REPORT_PENDING_SECONDS = 60;

/** The three operators that always have their own column, then everything else together. */
const SENDER_REPORT_OPERATORS = ['mci' => 'همراه اول', 'mtn' => 'ایرانسل', 'rightel' => 'رایتل', 'other' => 'سایر'];
/** Fixed colours of the operators' own brands; checked for colour-blind separation in this order. */
const SENDER_REPORT_OPERATOR_COLORS = ['mci' => '#0891b2', 'mtn' => '#d99a00', 'rightel' => '#a1197f', 'other' => '#5b6bd6'];

/** Status groups: key => [label, the OPERATOR_REPORT_STATUSES columns in it]. The first three make up «کل ارسال». */
const SENDER_REPORT_GROUPS = [
    'delivered' => ['تحویل‌شده', ['delivered']],
    'waiting'   => ['بدون گزارش تحویل', ['sent', 'unknown']],
    'failed'    => ['ناموفق', ['undelivered', 'expired', 'rejected', 'blacklisted', 'invalid_sender']],
    'queued'    => ['در صف', ['queued']],
    'cancelled' => ['لغوشده', ['cancelled']],
];

/** The raw statuses' names here: the two that are also a group carry the group's name. */
const SENDER_REPORT_STATUS_LABELS = ['delivered' => 'تحویل‌شده', 'sent' => 'بدون گزارش تحویل'] + OPERATOR_REPORT_STATUSES;

const SENDER_REPORT_NO_SENDER = 'بدون شماره';
const SENDER_REPORT_NO_GATEWAY = 'بدون درگاه ثبت‌شده';

/* ==========================================================================
   Cache
   ========================================================================== */

function sender_report_cache_seconds(): int {
    return max(0, (int)(env('SENDER_REPORT_CACHE_SECONDS', '300') ?? '300'));
}

function sender_report_cache_dir(): string {
    return $GLOBALS['__sender_report_cache_dir']
        ?? rtrim(sys_get_temp_dir(), '/') . '/ellsms-sender-report-' . substr(hash('sha256', APP_ROOT . '|' . (string)env('BACKEND_DB_NAME', '')), 0, 12);
}

/** Pure: identifies the state of the range — changes whenever one of its days is (re)built. */
function sender_report_fingerprint(array $builtDays): string {
    return hash('sha256', json_encode($builtDays));
}

function sender_report_cache_read(string $path): ?array {
    $raw = @file_get_contents($path);
    $data = $raw === false ? null : json_decode($raw, true);
    return is_array($data) && isset($data['fingerprint'], $data['checked_at'], $data['data']) ? $data : null;
}

function sender_report_cache_write(string $path, array $entry): void {
    $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    $json = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || @file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $path)) @unlink($tmp);
}

/**
 * $compute($builtDays)'s answer for $key over $from..$to, from the cache when it is still right. When
 * it is not, one request computes it (file lock) and the others are given the previous answer
 * meanwhile, or wait when there is none. A cache that cannot be written only costs the summary query.
 *
 * @param array<string,mixed> $key everything the answer depends on besides the range
 * @param callable(array<string,string>):array $compute
 */
function sender_report_cached(array $key, string $from, string $to, callable $compute): array {
    $dir = sender_report_cache_dir();
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $path = $dir . '/' . hash('sha256', json_encode([$key, $from, $to, SENDER_REPORT_CACHE_VERSION])) . '.json';
    $ttl = sender_report_cache_seconds();
    $fresh = static fn(?array $c): bool => $c !== null
        && time() - (int)$c['checked_at'] < (!empty($c['data']['pending']) ? min($ttl, SENDER_REPORT_PENDING_SECONDS) : $ttl);

    $cached = sender_report_cache_read($path);
    if ($fresh($cached)) return $cached['data'];

    $lock = @fopen($path . '.lock', 'c');
    if ($lock !== false && !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($cached !== null) { fclose($lock); return $cached['data']; }
        flock($lock, LOCK_EX);
        $cached = sender_report_cache_read($path);
        if ($fresh($cached)) { fclose($lock); return $cached['data']; }
    }
    try {
        $built = operator_report_built_days($from, $to);
        $fingerprint = sender_report_fingerprint($built);
        $data = $cached !== null && $cached['fingerprint'] === $fingerprint ? $cached['data'] : $compute($built);
        sender_report_cache_write($path, ['fingerprint' => $fingerprint, 'checked_at' => time(), 'data' => $data]);
        if ($cached === null) sender_report_cache_prune($dir);
        return $data;
    } finally {
        if ($lock !== false) fclose($lock);
    }
}

function sender_report_cache_prune(string $dir): void {
    $oldest = time() - SENDER_REPORT_CACHE_KEEP_SECONDS;
    foreach (glob($dir . '/*') ?: [] as $file) {
        if ((int)@filemtime($file) < $oldest) @unlink($file);
    }
}

/* ==========================================================================
   Queries (summary table only)
   ========================================================================== */

/**
 * Sums the summary's built days, grouped by $columns.
 *
 * @param list<string> $columns
 * @param array<string,string> $built
 * @param array{user_id?:?int,gateway_id?:?int,senders?:?list<string>} $filter
 * @return list<array<string,mixed>>
 */
function sender_report_query(array $columns, array $built, array $scope, bool $hideRemoved, array $filter = []): array {
    if ($built === []) return [];
    $p = array_keys($built);
    $w = 'period_date IN (' . implode(',', array_fill(0, count($p), '?')) . ')';
    [$scopeSql, $scopeParams] = operator_report_summary_scope_sql($scope);
    $w .= $scopeSql;
    array_push($p, ...$scopeParams);
    if ($hideRemoved) $w .= ' AND hidden = 0 AND channel NOT IN ' . admin_only_send_channels_sql();
    if (($filter['user_id'] ?? null) !== null) { $w .= ' AND user_id = ?'; $p[] = (int)$filter['user_id']; }
    if (($filter['gateway_id'] ?? null) !== null) $w .= operator_report_gateway_filter('gateway_id', (int)$filter['gateway_id'], $p);
    if (($filter['senders'] ?? null) !== null) {
        if ($filter['senders'] === []) return [];
        $w .= ' AND sender IN (' . implode(',', array_fill(0, count($filter['senders']), '?')) . ')';
        array_push($p, ...array_map('strval', $filter['senders']));
    }
    $cols = implode(', ', $columns);
    $st = db()->prepare("SELECT {$cols}, SUM(message_count) c, SUM(message_count * parts) p FROM ellsms_operator_report_daily WHERE {$w} GROUP BY {$cols}");
    $st->execute($p);
    return $st->fetchAll();
}

/**
 * The dataset behind the whole page: every (user, line, operator, gateway, status) group of the range,
 * with the names it needs, so nothing else has to be read for a cached page.
 *
 * @param array{members:?list<int>,bulk_org:int,bulk_user:int} $scope
 * @return array{rows:list<array>,users:array<int,array>,gateways:array<int,array>,as_of:?string,pending:int,parts_incomplete:bool}
 *   a row is [user id, line, operator key, operator name, gateway id, status, messages, parts]
 */
function sender_report_dataset(array $scope, bool $isAdmin, bool $hideRemoved, string $from, string $to): array {
    return sender_report_cached(['groups', $scope, $isAdmin, $hideRemoved], $from, $to, static function (array $built) use ($scope, $isAdmin, $hideRemoved, $from, $to): array {
        $columns = ['user_id', 'sender', 'operator', 'status'];
        // Which gateway carried a message is platform configuration: never even read for a customer.
        $withGateway = $isAdmin && operator_report_summary_has_gateway();
        if ($withGateway) $columns[] = 'gateway_id';
        $rows = [];
        foreach (sender_report_query($columns, $built, $scope, $hideRemoved) as $r) {
            $name = operator_display_name((string)$r['operator']);
            $rows[] = [(int)$r['user_id'], shared_line_mask((string)$r['sender'], $isAdmin), sender_report_operator_key($name), $name,
                (int)($r['gateway_id'] ?? 0), OPERATOR_REPORT_STORED_STATUSES[(string)$r['status']] ?? 'unknown', (int)$r['c'], (int)$r['p']];
        }
        return [
            'rows' => $rows,
            'users' => $isAdmin ? customer_counts_identities(array_values(array_unique(array_column($rows, 0)))) : [],
            'gateways' => $withGateway ? sender_report_gateways() : [],
            'as_of' => $built === [] ? null : $built[max(array_keys($built))],
            'pending' => sender_report_days($from, $to) - count($built),
            'parts_incomplete' => operator_report_parts_incomplete($from, $to),
        ];
    });
}

/**
 * The per-day (per-month for a long range) part: period => totals, for what is open on the page.
 * Rows are [period key, '', operator key, operator name, 0, status, messages, parts].
 *
 * @param array{user_id:?int,gateway_id:?int,senders:?list<string>} $filter raw (unmasked) lines
 */
function sender_report_daily_dataset(array $scope, bool $isAdmin, bool $hideRemoved, string $from, string $to, array $filter): array {
    return sender_report_cached(['daily', $scope, $isAdmin, $hideRemoved, $filter, sender_report_vip_key($scope)], $from, $to, static function (array $built) use ($scope, $hideRemoved, $from, $to, $filter): array {
        $granularity = sender_report_days($from, $to) <= STATUS_REPORT_DAILY_MAX_DAYS ? 'day' : 'month';
        $rows = [];
        foreach (sender_report_query(['period_date', 'operator', 'status'], $built, $scope, $hideRemoved, $filter) as $r) {
            $name = operator_display_name((string)$r['operator']);
            $rows[] = [status_report_period_key((string)$r['period_date'], $granularity), '', sender_report_operator_key($name), $name, 0,
                OPERATOR_REPORT_STORED_STATUSES[(string)$r['status']] ?? 'unknown', (int)$r['c'], (int)$r['p']];
        }
        return ['rows' => $rows, 'granularity' => $granularity, 'pending' => sender_report_days($from, $to) - count($built)];
    });
}

/** The VIP list a «مشتری ویژه» filtered dataset was made with (it can change between two requests). */
function sender_report_vip_key(array $scope): array {
    return ($scope['vip'] ?? '') === '' ? [] : vip_user_ids();
}

/** @return array<int,array{name:string,protocol:string,archived:bool}> every configured SMS gateway */
function sender_report_gateways(): array {
    try {
        $rows = db()->query('SELECT * FROM ellsms_sms_gateways')->fetchAll();
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) $out[(int)$r['id']] = ['name' => (string)$r['name'], 'protocol' => (string)($r['protocol'] ?? 'http'), 'archived' => $r['status'] === 'archived'];
    return $out;
}

/* ==========================================================================
   Pure helpers
   ========================================================================== */

/** Pure: how many days $from..$to holds. */
function sender_report_days(string $from, string $to): int {
    return (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
}

/**
 * Pure: the range in order, never past today and never longer than SENDER_REPORT_MAX_DAYS.
 *
 * @return array{0:string,1:string}
 */
function sender_report_range(string $from, string $to, string $today): array {
    if ($from > $to) [$from, $to] = [$to, $from];
    if ($to > $today) $to = $today;
    if ($from > $to) $from = $to;
    $oldest = (new DateTimeImmutable($to))->modify('-' . (SENDER_REPORT_MAX_DAYS - 1) . ' day')->format('Y-m-d');
    return [max($from, $oldest), $to];
}

/** Pure: an operator's display name as one of SENDER_REPORT_OPERATORS' keys. */
function sender_report_operator_key(string $name): string {
    return operator_logo_key($name) ?? 'other';
}

/** Pure: the SENDER_REPORT_GROUPS key of an OPERATOR_REPORT_STATUSES status. */
function sender_report_group(string $status): string {
    foreach (SENDER_REPORT_GROUPS as $key => [, $statuses]) if (in_array($status, $statuses, true)) return $key;
    return 'waiting';
}

/** Pure: an empty bucket. n / p = messages / parts that left for the operator («کل ارسال»). */
function sender_report_bucket(): array {
    return ['n' => 0, 'p' => 0, 'ops' => [], 'status' => [], 'groups' => array_fill_keys(array_keys(SENDER_REPORT_GROUPS), [0, 0]), 'users' => [], 'senders' => []];
}

/** Pure: adds one dataset row to a bucket. */
function sender_report_add(array &$b, array $row): void {
    [$uid, $sender, $opKey, , , $status, $n, $p] = $row;
    $group = sender_report_group($status);
    $b['groups'][$group][0] += $n;
    $b['groups'][$group][1] += $p;
    $b['status'][$status] = [($b['status'][$status][0] ?? 0) + $n, ($b['status'][$status][1] ?? 0) + $p];
    $b['users'][$uid] = true;
    $b['senders'][$sender] = true;
    if (in_array($status, OPERATOR_REPORT_NOT_SENT, true)) return;
    $b['n'] += $n;
    $b['p'] += $p;
    $b['ops'][$opKey] = [($b['ops'][$opKey][0] ?? 0) + $n, ($b['ops'][$opKey][1] ?? 0) + $p];
}

/**
 * Pure: dataset rows folded into buckets by one of their columns (0 user, 1 line, 2 operator key,
 * 3 operator name, 4 gateway), the largest first.
 *
 * @return array<int|string,array>
 */
function sender_report_fold(array $rows, int $column): array {
    $out = [];
    foreach ($rows as $row) {
        $key = $row[$column];
        $out[$key] ??= sender_report_bucket();
        sender_report_add($out[$key], $row);
    }
    uksort($out, static fn($a, $b): int => [$out[$b]['n'], $out[$b]['groups']['queued'][0], (string)$a] <=> [$out[$a]['n'], $out[$a]['groups']['queued'][0], (string)$b]);
    return $out;
}

/** Pure: all rows in one bucket. */
function sender_report_total(array $rows): array {
    $b = sender_report_bucket();
    foreach ($rows as $row) sender_report_add($b, $row);
    return $b;
}

/**
 * Pure: a typed line as it is compared: Latin digits only. A name (a customer sees «خط اشتراکی» for the platform's shared lines) is kept as typed.
 */
function sender_report_sender_input(string $raw): string {
    $raw = trim(report_latin_digits($raw));
    if (!preg_match('/^[\d\s+()-]+$/', $raw)) return mb_substr($raw, 0, 60);
    $digits = preg_replace('/\D/', '', $raw) ?? '';
    return mb_substr($digits, 0, 32);
}

/**
 * Pure: the lines of the dataset a typed value means: that very line (with or without 98), else every
 * line containing it.
 *
 * @param list<string> $lines
 * @return list<string>
 */
function sender_report_match(array $lines, string $typed): array {
    $lines = array_map('strval', $lines);
    $bare = static fn(string $l): string => preg_replace('/^98(?=\d{4,}$)/', '', $l) ?? $l;
    $exact = array_values(array_filter($lines, static fn(string $l): bool => $l === $typed || $bare($l) === $bare($typed)));
    return $exact !== [] ? $exact : array_values(array_filter($lines, static fn(string $l): bool => $l !== '' && str_contains($l, $typed)));
}

/**
 * The rows the page's filters leave.
 *
 * @param array{user_id:?int,gateway_id:?int,senders:?list<string>,vip:string} $f
 */
function sender_report_filter(array $rows, array $f, array $vipIds): array {
    return array_values(array_filter($rows, static fn(array $r): bool =>
        ($f['user_id'] === null || $r[0] === $f['user_id'])
        && ($f['gateway_id'] === null || $r[4] === $f['gateway_id'])
        && ($f['senders'] === null || in_array((string)$r[1], $f['senders'], true))
        && vip_filter_keeps($f['vip'], $r[0], $vipIds)));
}

/**
 * The real line numbers behind the lines shown. An admin sees the real ones; for a customer a shared
 * line's label stands for every platform line shown under it.
 *
 * @param list<string>|null $shown
 * @return list<string>|null
 */
function sender_report_raw_senders(?array $shown, bool $isAdmin): ?array {
    if ($shown === null || $isAdmin) return $shown;
    $out = [];
    foreach ($shown as $label) {
        $masked = array_keys(array_filter(shared_line_numbers(), static fn(string $l): bool => $l === $label));
        array_push($out, ...($masked !== [] ? array_map('strval', $masked) : [$label]));
    }
    return $out;
}

/* ==========================================================================
   Rendering
   ========================================================================== */

/** «۱۲٫۵٪» */
function sender_report_percent(int $part, int $whole): string {
    return to_persian_digits(str_replace('.', '٫', (string)operator_report_percent($part, $whole))) . '٪';
}

/** The operator's logo on its own tile; an operator without a logo gets a SIM card drawing. */
function sender_report_operator_mark(string $key, int $size = 24): string {
    $logo = operator_logo($key, $size);
    if ($logo === '') {
        $logo = '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true">'
            . '<path d="M7 3h7l5 5v11a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/><rect x="8.5" y="11" width="7" height="6" rx="1"/><path d="M12 11v6M8.5 14h7"/></svg>';
    }
    return '<span class="snd-mark snd-op-' . e($key) . '">' . $logo . '</span>';
}

/** A gateway's icon: a radio tower for an SMPP link, a cloud for a web service, a dashed ring for none. */
function sender_report_gateway_mark(int $id, ?array $gateway): string {
    $path = match (true) {
        $id === 0 || $gateway === null => '<circle cx="12" cy="12" r="8" stroke-dasharray="3 3"/><path d="M9 12h6"/>',
        $gateway['protocol'] === 'smpp' => '<path d="m12 10-4 11M12 10l4 11M9.5 17h5"/><circle cx="12" cy="8" r="1.6"/><path d="M8.2 11.6a5 5 0 0 1 0-7.2M15.8 4.4a5 5 0 0 1 0 7.2M5.6 14a9 9 0 0 1 0-12M18.4 2a9 9 0 0 1 0 12"/>',
        default => '<path d="M7 18a4.5 4.5 0 0 1-.6-9 6 6 0 0 1 11.5 1.2A4 4 0 0 1 17.5 18"/><path d="M12 21v-8m-3 3 3-3 3 3"/>',
    };
    // Four tints told apart by icon and name as well; fixed per gateway so a filter never recolours it.
    $tint = $id === 0 || $gateway === null ? 'none' : (string)($id % 4);
    return '<span class="snd-mark snd-gw-' . $tint . '"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg></span>';
}

/** The delivered / no report / failed split as a thin bar. */
function sender_report_status_bar(array $b): string {
    $html = '<span class="snd-bar" role="img" aria-label="' . e(implode('، ', array_map(
        static fn(string $g): string => SENDER_REPORT_GROUPS[$g][0] . ' ' . sender_report_percent($b['groups'][$g][0], $b['n']), ['delivered', 'waiting', 'failed']))) . '">';
    foreach (['delivered', 'waiting', 'failed'] as $g) {
        if ($b['groups'][$g][0] > 0) $html .= '<i class="is-' . $g . '" style="flex-grow:' . $b['groups'][$g][0] . '"></i>';
    }
    return $html . '</span>';
}

/**
 * Stacked columns, one per period, split by operator, with a tooltip on each. Table below has the numbers.
 *
 * @param array<string,string> $periods key => label
 * @param array<string,array> $byPeriod
 */
function sender_report_chart(array $periods, array $byPeriod): string {
    $max = max(1, ...array_map(static fn(string $k): int => $byPeriod[$k]['n'] ?? 0, array_keys($periods)));
    $labels = array_values($periods);
    $every = (int)ceil(count($labels) / 10);
    $html = '<div class="snd-chart-wrap"><div class="snd-chart"><span class="snd-chart-max">' . operator_report_num($max) . '</span>';
    foreach (array_keys($periods) as $i => $key) {
        $b = $byPeriod[$key] ?? sender_report_bucket();
        $tip = '<b>' . e($labels[$i]) . '</b><span>کل: ' . operator_report_num($b['n']) . ' پیام · ' . operator_report_num($b['p']) . ' پارت</span>';
        $stack = '';
        foreach (SENDER_REPORT_OPERATORS as $op => $label) {
            $n = $b['ops'][$op][0] ?? 0;
            if ($n === 0) continue;
            $tip .= '<span><i class="snd-dot snd-op-' . $op . '"></i>' . e($label) . ': ' . operator_report_num($n) . '</span>';
            $stack .= '<i class="snd-op-' . $op . '" style="flex-grow:' . $n . '"></i>';
        }
        $edge = $i < 3 ? ' at-start' : ($i >= count($labels) - 3 ? ' at-end' : '');
        $html .= '<div class="snd-col' . $edge . '" tabindex="0"><div class="snd-col-plot"><div class="snd-stack" style="height:' . round($b['n'] * 100 / $max, 2) . '%">' . $stack . '</div></div>'
            . '<span class="snd-col-label">' . ($i % $every === 0 ? e(preg_replace('~^[۰-۹]{4}/~u', '', $labels[$i]) ?? $labels[$i]) : '&nbsp;') . '</span>'
            . '<div class="snd-tip" role="tooltip">' . $tip . '</div></div>';
    }
    return $html . '</div></div>';
}
