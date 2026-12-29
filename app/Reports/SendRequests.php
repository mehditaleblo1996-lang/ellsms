<?php
/**
 * ELLSMS — «ارسال‌های پیامک انبوه»: the sent-messages report with one row per SEND instead of one row
 * per recipient (public/reports-v2.php ?type=onetomany, docs/onetomany-sends.md).
 *
 * A one-to-many send (oneToMany: one text for many numbers) is shown as a single request with its
 * text, line, type, format, parts, time and «توضیحات ارسال» — how many numbers it had and how many of
 * them were sent, delivered, failed or are still queued. Two sources, nothing copied:
 *
 * Only sends to MORE THAN ONE number are listed: a send to a single number (an API verification code,
 * a one-off panel message) is not one-to-many and stays in the per-recipient list only.
 *
 *   attempt  ellsms_message_attempts grouped by (user, reference_type, reference_id, day): a direct
 *            send («ارسال پیامک», API) records every recipient under one reference id, a schedule
 *            under its schedule id (so each run day is its own request)
 *   bulk     ellsms_bulk_jobs of type 'onetomany' (a large «ارسال پیامک» send, or «ارسال با کد پستی»
 *            from app/AimedBulk.php) or 'gradual' — their
 *            counters (total/sent/failed_rows) give the numbers; delivery is counted for the page only
 *
 * P2P («نظیر به نظیر», manyToMany) and smart sends are not one-to-many and stay on their own pages.
 * A request opens the per-recipient list filtered to it (sent_report_filters() 'group').
 */

declare(strict_types=1);

require_once __DIR__ . '/SentMessages.php';

/** Request types this view lists: key => label (a subset of sent_report_types()). */
function send_requests_types(): array {
    return [
        'direct'    => 'عادی / API',
        'onetomany' => 'پیامک انبوه',
        'gradual'   => 'ارسال تدریجی',
        'schedule'  => 'زمان‌بندی‌شده',
    ];
}

/** Bulk job states as the view shows them. */
const SEND_REQUESTS_JOB_STATUS = [
    'staged' => 'منتظر تأیید', 'pending' => 'در صف', 'processing' => 'در حال ارسال',
    'done' => 'انجام‌شده', 'cancelled' => 'لغوشده', 'failed' => 'ناموفق',
];

/**
 * The two grouped sources as SELECTs with the same columns, or [] when the filters rule one out.
 *
 * @return list<array{sql:string, params:list<mixed>}>
 */
function send_requests_sources(array $f, ?array $scope, bool $hide): array {
    $type = $f['type'];
    $out = [];
    $userFilter = static function (string $col) use ($f, $scope): array {
        $where = [];
        $params = [];
        if ($f['user_id'] !== 0) { $where[] = "{$col} = ?"; $params[] = report_user_filter_id($f['user_id']); }
        if (($f['vip'] ?? '') !== '') {
            [$vipSql, $vipIds] = vip_condition_sql($f['vip'], vip_user_ids(), $col);
            if ($vipSql !== '') { $where[] = substr($vipSql, 5); array_push($params, ...$vipIds); }
        }
        if ($scope !== null) {
            $ids = array_values(array_map('intval', $scope));
            $where[] = $ids === [] ? '1 = 0' : "{$col} IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        return [$where, $params];
    };
    $like = static fn(string $v): string => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v) . '%';
    $ref = $f['ref'] !== '' ? sent_report_resolve_ref($f['ref']) : null;
    $refJob = ctype_digit(ltrim($f['ref'], '#')) && strlen(ltrim($f['ref'], '#')) < 12 ? (int)ltrim($f['ref'], '#') : 0;

    // ---- direct and scheduled sends, grouped per request
    $refTypes = array_values(array_intersect_key(['direct' => 'direct_send', 'schedule' => 'schedule'], $type === '' ? ['direct' => 1, 'schedule' => 1] : [$type => 1]));
    $report = backend_message_attempts_have_report_columns();
    if ($refTypes !== [] && ($report || ($f['sender'] === '' && $f['q'] === '')) && ($f['ref'] === '' || $ref !== null)) {
        $where = ['a.attempted_at >= ?', 'a.attempted_at < ?', "a.status IN ('accepted','failed','queued','unknown','rejected')", 'a.destination IS NOT NULL',
                  'a.reference_type IN (' . implode(',', array_fill(0, count($refTypes), '?')) . ')'];
        $params = [$f['from_utc'], $f['to_utc'], ...$refTypes];
        [$uw, $up] = $userFilter('a.user_id');
        array_push($where, ...$uw);
        array_push($params, ...$up);
        if ($f['sender'] !== '') { $where[] = 'a.originator LIKE ?'; $params[] = '%' . $f['sender'] . '%'; }
        if ($f['q'] !== '') { $where[] = 'a.content LIKE ?'; $params[] = $like($f['q']); }
        if ($ref !== null) {
            // A message id of one of its recipients finds the request it belongs to.
            if ($ref[0] !== 'attempt') {
                $where[] = '1 = 0';
            } else {
                $where[] = '(a.reference_type, a.reference_id) IN (SELECT r.reference_type, r.reference_id FROM ellsms_message_attempts r WHERE r.id = ?)';
                $params[] = $ref[1];
            }
        }
        $s = sent_report_status_sql('attempt');
        $parts = message_parts_sql('ellsms_message_attempts', 'a', $report ? 'a.content' : 'NULL');
        $out[] = [
            'sql' => "SELECT 'attempt' AS source, MIN(a.id) AS id, MIN(a.attempted_at) AS sort_time, a.user_id,
                             a.reference_type AS ref_type, a.reference_id AS ref_id,
                             " . ($report ? 'MAX(a.originator)' : 'NULL') . " AS originator,
                             " . ($report ? 'MAX(a.content)' : 'NULL') . " AS content,
                             NULL AS job_type, NULL AS throttle_count, NULL AS job_status, NULL AS title,
                             COUNT(*) AS total,
                             SUM({$s} IN ('sent','delivered')) AS ok_count,
                             SUM({$s} = 'delivered') AS delivered_count,
                             SUM({$s} = 'failed') AS failed_count,
                             SUM({$parts}) AS total_parts
                      FROM ellsms_message_attempts a
                      WHERE " . implode(' AND ', $where) . hidden_messages_exclude_sql('attempt', 'a.id', $hide) . "
                      GROUP BY a.user_id, a.reference_type, a.reference_id, DATE(a.attempted_at)
                      HAVING COUNT(*) > 1",
            'params' => $params,
        ];
    }

    // ---- one-to-many and gradual bulk jobs
    if (in_array($type, ['', 'onetomany', 'gradual'], true) && ($f['ref'] === '' || $refJob > 0 || ($ref !== null && $ref[0] === 'bulk'))) {
        $where = ['j.created_at >= ?', 'j.created_at < ?', "j.type IN ('onetomany','gradual')", 'j.total_rows > 1'];
        $params = [$f['from_utc'], $f['to_utc']];
        [$uw, $up] = $userFilter('j.user_id');
        array_push($where, ...$uw);
        array_push($params, ...$up);
        if ($type === 'onetomany') $where[] = "j.type = 'onetomany' AND j.throttle_count IS NULL";
        if ($type === 'gradual') $where[] = "(j.type = 'gradual' OR j.throttle_count IS NOT NULL)";
        if ($f['sender'] !== '') { $where[] = 'j.originator LIKE ?'; $params[] = '%' . $f['sender'] . '%'; }
        if ($f['q'] !== '') {
            // One text for every row: the job's first row carries it.
            $where[] = '(SELECT fi.content FROM ellsms_bulk_items fi WHERE fi.job_id = j.id ORDER BY fi.id LIMIT 1) LIKE ?';
            $params[] = $like($f['q']);
        }
        if ($ref !== null && $ref[0] === 'bulk') {
            $where[] = 'j.id = (SELECT r.job_id FROM ellsms_bulk_items r WHERE r.id = ?)';
            $params[] = $ref[1];
        } elseif ($refJob > 0) {
            $where[] = 'j.id = ?';
            $params[] = $refJob;
        }
        $out[] = [
            'sql' => "SELECT 'bulk' AS source, j.id, j.created_at AS sort_time, j.user_id,
                             NULL AS ref_type, NULL AS ref_id, j.originator, NULL AS content,
                             j.type AS job_type, j.throttle_count, j.status AS job_status, j.title,
                             j.total_rows AS total, j.sent_rows AS ok_count, NULL AS delivered_count,
                             j.failed_rows AS failed_count, NULL AS total_parts
                      FROM ellsms_bulk_jobs j
                      WHERE " . implode(' AND ', $where) . hidden_messages_exclude_sql('bulk_job', 'j.id', $hide),
            'params' => $params,
        ];
    }
    return $out;
}

/** How many requests the view holds under the filters. */
function send_requests_count(array $f, ?array $scope, bool $hide): int {
    $total = 0;
    foreach (send_requests_sources($f, $scope, $hide) as $src) {
        $st = db()->prepare("SELECT COUNT(*) FROM ({$src['sql']}) x");
        $st->execute($src['params']);
        $total += (int)$st->fetchColumn();
    }
    return $total;
}

/**
 * Totals for the summary cards: requests, numbers, sent, failed, queued.
 *
 * @return array{requests:int, total:int, ok:int, failed:int, queued:int}
 */
function send_requests_summary(array $f, ?array $scope, bool $hide): array {
    $out = ['requests' => 0, 'total' => 0, 'ok' => 0, 'failed' => 0, 'queued' => 0];
    foreach (send_requests_sources($f, $scope, $hide) as $src) {
        $st = db()->prepare("SELECT COUNT(*) AS n, SUM(total) AS t, SUM(ok_count) AS o, SUM(failed_count) AS fl,
                                    SUM(CASE WHEN job_status IN ('cancelled','failed','done') THEN 0 ELSE GREATEST(total - ok_count - failed_count, 0) END) AS q
                             FROM ({$src['sql']}) x");
        $st->execute($src['params']);
        $r = $st->fetch() ?: [];
        $out['requests'] += (int)($r['n'] ?? 0);
        $out['total'] += (int)($r['t'] ?? 0);
        $out['ok'] += (int)($r['o'] ?? 0);
        $out['failed'] += (int)($r['fl'] ?? 0);
        $out['queued'] += (int)($r['q'] ?? 0);
    }
    return $out;
}

/** One page of requests, newest first, decorated for display. */
function send_requests_page(array $f, ?array $scope, bool $hide, int $offset, int $per): array {
    $sources = send_requests_sources($f, $scope, $hide);
    if ($sources === []) return [];
    $sql = implode(' UNION ALL ', array_map(static fn(array $s): string => '(' . $s['sql'] . ')', $sources))
         . ' ORDER BY sort_time DESC, id DESC LIMIT ' . max(1, $per) . ' OFFSET ' . max(0, $offset);
    $st = db()->prepare($sql);
    $st->execute(array_merge(...array_map(static fn(array $s): array => $s['params'], $sources)));
    return send_requests_decorate($st->fetchAll());
}

/**
 * Pure: whether $me may cancel this row from the list — a bulk job still queued or sending, of the
 * viewer's own (or any, for an admin); the same rule bulk_cancel_campaign() enforces.
 */
function send_requests_can_cancel(array $row, int $viewerId, bool $isAdmin): bool {
    return $row['source'] === 'bulk'
        && in_array((string)$row['job_status'], ['pending', 'processing'], true)
        && ($isAdmin || (int)$row['user_id'] === $viewerId);
}

/** Adds text, delivery counts, labels and links to raw request rows. */
function send_requests_decorate(array $rows): array {
    if ($rows === []) return [];
    $jobIds = array_values(array_map(static fn(array $r): int => (int)$r['id'], array_filter($rows, static fn(array $r): bool => $r['source'] === 'bulk')));
    $jobInfo = [];
    if ($jobIds !== []) {
        // The text (one per job) and, per job, the delivery/queued counts its items hold right now.
        $in = implode(',', array_fill(0, count($jobIds), '?'));
        $parts = message_parts_sql('ellsms_bulk_items', 'i', 'i.content');
        $s = sent_report_status_sql('bulk');
        $st = db()->prepare("SELECT i.job_id, COUNT(*) AS total, SUM({$s} IN ('sent','delivered')) AS ok_count,
                                    SUM({$s} = 'delivered') AS delivered_count, SUM({$s} = 'failed') AS failed_count,
                                    SUM({$s} = 'queued') AS queued_count, SUM({$s} = 'cancelled') AS cancelled_count,
                                    SUM({$parts}) AS total_parts, MIN(i.id) AS first_id
                             FROM ellsms_bulk_items i WHERE i.job_id IN ({$in}) GROUP BY i.job_id");
        $st->execute($jobIds);
        foreach ($st->fetchAll() as $r) $jobInfo[(int)$r['job_id']] = $r;
        $firstIds = array_filter(array_map(static fn(array $r): int => (int)$r['first_id'], $jobInfo));
        if ($firstIds !== []) {
            $ct = db()->prepare('SELECT job_id, content FROM ellsms_bulk_items WHERE id IN (' . implode(',', array_fill(0, count($firstIds), '?')) . ')');
            $ct->execute(array_values($firstIds));
            foreach ($ct->fetchAll() as $r) $jobInfo[(int)$r['job_id']]['content'] = (string)$r['content'];
        }
    }
    $users = backend_users_by_ids(array_column($rows, 'user_id'));
    $types = send_requests_types();
    foreach ($rows as &$row) {
        $user = $users[(int)$row['user_id']] ?? null;
        $row['username'] = $user ? (string)$user['username'] : '#' . $row['user_id'];
        $row['vip'] = vip_is((int)$row['user_id']);
        $queued = 0;
        $cancelled = 0;
        if ($row['source'] === 'bulk') {
            $info = $jobInfo[(int)$row['id']] ?? null;
            $row['content'] = (string)($info['content'] ?? '');
            if ($info !== null && (int)$info['total'] >= (int)$row['total']) {
                // The items are the truth while they are all there (an archived job keeps only its
                // counters, which are used as they are).
                $row['total'] = max((int)$row['total'], (int)$info['total']);
                $row['ok_count'] = (int)$info['ok_count'];
                $row['delivered_count'] = (int)$info['delivered_count'];
                $row['failed_count'] = (int)$info['failed_count'];
                $row['total_parts'] = (int)$info['total_parts'];
                $queued = (int)$info['queued_count'];
                $cancelled = (int)$info['cancelled_count'];
            } elseif (!in_array((string)$row['job_status'], ['done', 'cancelled', 'failed'], true)) {
                $queued = max(0, (int)$row['total'] - (int)$row['ok_count'] - (int)$row['failed_count']);
            }
            $row['type_key'] = ($row['job_type'] === 'gradual' || $row['throttle_count'] !== null) ? 'gradual' : 'onetomany';
            $row['ref'] = '#' . (int)$row['id'];
            $row['link'] = '/messages/bulk-jobs?id=' . (int)$row['id'];
            $row['state_label'] = SEND_REQUESTS_JOB_STATUS[(string)$row['job_status']] ?? (string)$row['job_status'];
            $row['state_class'] = match ((string)$row['job_status']) {
                'done' => 'delivered', 'cancelled', 'failed' => 'failed', default => 'pending',
            };
        } else {
            $row['type_key'] = $row['ref_type'] === 'schedule' ? 'schedule' : 'direct';
            $row['ref'] = sent_report_public_ref('attempt', (int)$row['id']);
            $row['link'] = null; // the page builds it: the per-recipient list filtered to this request
            $row['state_label'] = 'انجام‌شده';
            $row['state_class'] = 'delivered';
        }
        $row['total'] = (int)$row['total'];
        $row['ok_count'] = (int)$row['ok_count'];
        $row['delivered_count'] = (int)($row['delivered_count'] ?? 0);
        $row['failed_count'] = (int)$row['failed_count'];
        $row['queued_count'] = $queued;
        $row['cancelled_count'] = $cancelled;
        $content = (string)($row['content'] ?? '');
        $row['format_label'] = $content === '' ? '—' : (sent_report_format($content) === 'UCS2' ? 'فارسی' : 'انگلیسی');
        $row['parts'] = $row['total'] > 0 && (int)($row['total_parts'] ?? 0) > 0
            ? max(1, (int)round((int)$row['total_parts'] / $row['total']))
            : ($content === '' ? 0 : sms_parts($content));
        $row['type_label'] = $types[$row['type_key']] ?? $row['type_key'];
        $row['group'] = $row['source'] === 'bulk'
            ? 'B' . (int)$row['id']
            : ($row['ref_type'] === 'schedule' ? 'S' : 'D') . ':' . (string)$row['ref_id'];
    }
    unset($row);
    return $rows;
}

/**
 * Pure: the shares of a request's numbers for the «توضیحات ارسال» bar, in percent (whole numbers
 * that add up to 100 when there is anything to show).
 *
 * @return array{ok:int, failed:int, queued:int}
 */
function send_requests_shares(int $total, int $ok, int $failed, int $queued): array {
    if ($total <= 0) return ['ok' => 0, 'failed' => 0, 'queued' => 0];
    $okP = (int)round($ok / $total * 100);
    $failedP = (int)round($failed / $total * 100);
    $queuedP = max(0, min(100 - $okP - $failedP, (int)round($queued / $total * 100)));
    return ['ok' => min(100, $okP), 'failed' => max(0, min(100 - $okP, $failedP)), 'queued' => $queuedP];
}
