<?php
/**
 * Telegram user-account service — «گزارش تلگرام»: every Telegram message across all sends, with
 * filters, totals, a per-day table and CSV. A customer sees their own; an admin sees everyone's with
 * a customer filter and a per-customer table. Queries: app/TelegramReport.php.
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Reports/CustomerMessageCounts.php'; // customer_counts_date_query()
$me = require_login();
tg_require_user($me);
$pageTitle = 'گزارش تلگرام';
$active = 'telegram_report';
$isAdmin = is_admin();

$from = jalali_request_to_gregorian('from') ?? date('Y-m-d', strtotime('-29 day'));
$to = jalali_request_to_gregorian('to') ?? date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];
$pick = static fn(string $key, array $allowed): string => in_array((string)($_GET[$key] ?? ''), $allowed, true) ? (string)$_GET[$key] : '';
$filters = [
    'from' => $from, 'to' => $to,
    'status' => $pick('status', TG_MESSAGE_STATUSES),
    'kind' => $pick('kind', array_keys(TG_KINDS)),
    'source' => $pick('source', array_keys(TG_SOURCES)),
    'phone' => trim((string)($_GET['phone'] ?? '')),
];
$userRef = $isAdmin ? trim(from_persian_digits((string)($_GET['user'] ?? ''))) : '';
if ($userRef !== '') {
    // An unknown customer matches nothing (id 0) instead of quietly showing everyone.
    $filters['user_id'] = backend_find_user_id_by_username($userRef) ?? (ctype_digit($userRef) ? (int)$userRef : 0);
}
$query = customer_counts_date_query($from, $to)
    + array_filter(['status' => $filters['status'], 'kind' => $filters['kind'], 'source' => $filters['source'], 'phone' => $filters['phone'], 'user' => $userRef], static fn(string $v): bool => $v !== '');

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="telegram-report-' . $from . '_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['id', 'send_id'], $isAdmin ? ['user_id', 'username'] : [],
        ['phone', 'kind', 'source', 'text', 'attachment', 'status', 'status_fa', 'error', 'created_at', 'sent_at', 'read_at', 'cost', 'sender_account']), ',', '"', '');
    $names = [];
    foreach (tg_report_each($me, $filters) as $r) {
        $uid = (int)$r['user_id'];
        if ($isAdmin && !isset($names[$uid])) $names[$uid] = backend_usernames_by_ids([$uid])[$uid] ?? '';
        fputcsv($out, csv_safe_row(array_merge([$r['id'], $r['campaign_id']], $isAdmin ? [$uid, $names[$uid]] : [], [
            $r['phone'], TG_KINDS[$r['kind']] ?? $r['kind'], TG_SOURCES[$r['source']] ?? $r['source'], $r['content'], $r['media_name'],
            $r['status'], tg_status_label((string)$r['status']), $r['error_code'] ? tg_error_label((string)$r['error_code']) : '',
            $r['created_at'], $r['sent_at'], $r['read_at'], $r['cost'], $r['account_phone'],
        ])), ',', '"', '');
    }
    exit;
}

$summary = tg_report_summary($me, $filters);
$lookups = tg_report_lookups($me, $filters);
$days = tg_report_by_day($me, $filters);
$byUser = $isAdmin && !isset($filters['user_id']) ? tg_report_by_user($me, $filters) : [];
$per = 100;
$total = $summary['total'];
[$page, $offset] = pager_offset($total, $per);
$rows = tg_report_messages($me, $filters, $per, $offset);
$usernames = $isAdmin ? backend_usernames_by_ids(array_values(array_unique(array_merge(array_column($rows, 'user_id'), array_column($byUser, 'user_id'))))) : [];
$num = static fn(int $n): string => to_persian_digits(number_format($n));
$percent = static fn(int $part, int $whole): string => $whole > 0 ? to_persian_digits((string)round($part * 100 / $whole)) . '٪' : '—';

require __DIR__ . '/../app/views/header.php';
?>
<?= tg_unavailable_banner($me) ?>
<div class="card">
  <h2>گزارش تلگرام</h2>
  <form method="get" class="toolbar">
    <label>از تاریخ <?= jalali_date_select('from', $from) ?></label>
    <label>تا تاریخ <?= jalali_date_select('to', $to) ?></label>
    <label>وضعیت
      <select name="status"><option value="">همه</option>
        <?php foreach (TG_MESSAGE_STATUSES as $s): ?><option value="<?= $s ?>"<?= $filters['status'] === $s ? ' selected' : '' ?>><?= e(tg_status_label($s)) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>نوع
      <select name="kind"><option value="">همه</option>
        <?php foreach (TG_KINDS as $k => $label): ?><option value="<?= e($k) ?>"<?= $filters['kind'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>منبع
      <select name="source"><option value="">همه</option>
        <?php foreach (TG_SOURCES as $k => $label): ?><option value="<?= e($k) ?>"<?= $filters['source'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>شماره‌ی گیرنده <input type="text" name="phone" class="ltr" value="<?= e($filters['phone']) ?>" placeholder="0912…"></label>
    <?php if ($isAdmin): ?><label>کاربر (نام کاربری یا شناسه) <input type="text" name="user" class="ltr" value="<?= e($userRef) ?>"></label><?php endif; ?>
    <button class="btn btn-primary">نمایش</button>
    <a class="btn" href="/telegram-report.php">پاک کردن فیلترها</a>
    <a class="btn" href="/telegram-report.php?<?= e(http_build_query($query + ['export' => 'csv'])) ?>">دریافت CSV</a>
  </form>
</div>

<div class="grid grid-4" style="margin-top:18px">
  <div class="stat"><div class="stat-label">کل پیام‌ها</div><div class="stat-value"><?= $num($summary['total']) ?></div>
    <div class="stat-foot">در صف: <?= $num($summary['pending']) ?> · لغوشده: <?= $num($summary['cancelled']) ?></div></div>
  <div class="stat"><div class="stat-label">ارسال‌شده</div><div class="stat-value"><?= $num($summary['sent']) ?></div>
    <div class="stat-foot">خوانده‌شده: <?= $num($summary['read']) ?> (<?= $percent($summary['read'], $summary['sent']) ?>)</div></div>
  <div class="stat"><div class="stat-label">ناموفق</div><div class="stat-value"><?= $num($summary['failed']) ?></div>
    <div class="stat-foot">بدون هزینه</div></div>
  <div class="stat"><div class="stat-label">هزینه‌ی پیام‌ها (ریال)</div><div class="stat-value"><?= $num($summary['cost']) ?></div>
    <div class="stat-foot">بررسی شماره در همین بازه: <?= $num($lookups['checked']) ?> شماره، <?= $num($lookups['cost']) ?> ریال</div></div>
</div>

<?php if ($byUser): ?>
<div class="card" style="margin-top:18px">
  <h2>به تفکیک کاربر</h2>
  <div class="table-wrap">
  <table>
    <tr><th>کاربر</th><th>کل</th><th>ارسال‌شده</th><th>خوانده‌شده</th><th>ناموفق</th><th>در صف</th><th>هزینه (ریال)</th></tr>
    <?php foreach ($byUser as $u): ?>
      <tr>
        <td><a href="/telegram-report.php?<?= e(http_build_query(['user' => $usernames[$u['user_id']] ?? (string)$u['user_id']] + $query)) ?>"><?= e($usernames[$u['user_id']] ?? (string)$u['user_id']) ?></a></td>
        <td class="num"><?= $num($u['total']) ?></td><td class="num"><?= $num($u['sent']) ?></td><td class="num"><?= $num($u['read']) ?></td>
        <td class="num"><?= $num($u['failed']) ?></td><td class="num"><?= $num($u['pending']) ?></td><td class="num"><?= $num($u['cost']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  </div>
  <?php if (count($byUser) === 100): ?><p class="hint">فقط ۱۰۰ کاربر با بیشترین پیام نمایش داده می‌شود.</p><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($days): ?>
<div class="card" style="margin-top:18px">
  <h2>به تفکیک روز</h2>
  <div class="table-wrap">
  <table>
    <tr><th>روز</th><th>کل</th><th>ارسال‌شده</th><th>خوانده‌شده</th><th>ناموفق</th><th>در صف</th><th>هزینه (ریال)</th></tr>
    <?php foreach ($days as $d): ?>
      <tr>
        <td class="num"><?= jdate($d['date'], false) ?></td>
        <td class="num"><?= $num($d['total']) ?></td><td class="num"><?= $num($d['sent']) ?></td><td class="num"><?= $num($d['read']) ?></td>
        <td class="num"><?= $num($d['failed']) ?></td><td class="num"><?= $num($d['pending']) ?></td><td class="num"><?= $num($d['cost']) ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
  </div>
</div>
<?php endif; ?>

<div class="card" style="margin-top:18px">
  <h2>پیام‌ها</h2>
  <div class="table-wrap">
  <table>
    <tr><th>زمان ثبت</th><?php if ($isAdmin): ?><th>کاربر</th><?php endif; ?><th>گیرنده</th><th>متن</th><th>نوع</th><th>منبع</th><th>وضعیت</th><th>زمان ارسال</th><th>زمان خواندن</th><th>اکانت فرستنده</th><th>هزینه (ریال)</th></tr>
    <?php foreach ($rows as $r): ?>
      <?php $text = (string)($r['content'] ?? '') !== '' ? (string)$r['content'] : 'پیوست: ' . $r['media_name']; ?>
      <tr>
        <td class="num"><a href="/telegram-send.php?id=<?= (int)$r['campaign_id'] ?>" title="همین ارسال"><?= jdate((string)$r['created_at']) ?></a></td>
        <?php if ($isAdmin): ?><td><?= e($usernames[(int)$r['user_id']] ?? (string)$r['user_id']) ?></td><?php endif; ?>
        <td class="msisdn ltr"><?= e((string)$r['phone']) ?></td>
        <td class="msg-preview" title="<?= e($text) ?>"><?= e(mb_strimwidth($text, 0, 60, '…')) ?></td>
        <td><?= e(TG_KINDS[$r['kind']] ?? $r['kind']) ?></td>
        <td><?= e(TG_SOURCES[$r['source']] ?? $r['source']) ?></td>
        <td><?= tg_status_badge((string)$r['status']) ?><?php if ($r['error_code']): ?><div class="muted"><?= e(tg_error_label((string)$r['error_code'])) ?></div><?php endif; ?></td>
        <td class="num"><?= $r['sent_at'] ? jdate((string)$r['sent_at']) : '—' ?></td>
        <td class="num"><?= $r['read_at'] ? jdate((string)$r['read_at']) : '—' ?></td>
        <td class="ltr"><?= $r['account_phone'] ? e(tg_mask_phone((string)$r['account_phone'])) : '' ?></td>
        <td class="num"><?= $num((int)$r['cost']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="<?= $isAdmin ? 11 : 10 ?>" class="empty">در این بازه و با این فیلترها پیامی نیست.</td></tr><?php endif; ?>
  </table>
  </div>
  <?= pager_links($page, pager_pages($total, $per), $query, 'page', $total) ?>
</div>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
