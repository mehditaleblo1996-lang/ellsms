<?php
/**
 * «گزارش Bale» (docs/bale-gateways.md): what went to the Bale messenger through the Bale gateways.
 * A customer sees their own organization's messages, without the provider; a platform admin sees all of
 * them, filtered by customer and gateway, and the same numbers summed per customer and per provider.
 * ?export=csv downloads the filtered messages.
 */
require_once __DIR__ . '/../app/bootstrap.php';
$me = require_login();
$pageTitle = 'گزارش Bale';
$active = 'bale';
$isAdmin = is_admin();

if (!balegw_ready()) {
    http_response_code(503);
    exit('سرویس Bale هنوز نصب نشده است (مایگریشن 2027_01_10_bale_gateways.sql اعمال نشده).');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (impersonation_guard_post('send.direct')) redirect('/bale-report.php');
    $id = (int)($_POST['id'] ?? 0);
    if (($_POST['do'] ?? '') === 'cancel') {
        balegw_send_cancel($me, $id)
            ? flash('success', 'پیام‌های باقی‌مانده لغو شد؛ هزینه‌ی آن‌ها کسر نمی‌شود.')
            : flash('error', 'پیامی در صف این ارسال نمانده است.');
    } elseif (($_POST['do'] ?? '') === 'refund' && $isAdmin) {
        balegw_message_refund($id, (int)$me['id'])
            ? flash('success', 'پیام ناموفق ثبت شد و هزینه به کیف پول مشتری برگشت.')
            : flash('error', 'این پیام در وضعیت نامشخص نیست.');
    }
    redirect('/bale-report.php' . (($q = (string)($_POST['back'] ?? '')) !== '' ? '?' . ltrim(str_replace(["\r", "\n"], '', $q), '?') : ''));
}

$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
$monthAgo = (new DateTimeImmutable('-29 days', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
$from = jalali_request_to_gregorian('from') ?? $monthAgo;
$to = jalali_request_to_gregorian('to') ?? $today;
if ($from > $to) [$from, $to] = [$to, $from];
$status = array_key_exists((string)($_GET['status'] ?? ''), BALEGW_STATUSES) ? (string)$_GET['status'] : '';
$kind = array_key_exists((string)($_GET['kind'] ?? ''), BALEGW_KINDS) ? (string)$_GET['kind'] : '';
$mobileRaw = trim(from_persian_digits((string)($_GET['mobile'] ?? '')));
$sendId = max(0, (int)($_GET['send'] ?? 0));
$gatewayId = $isAdmin ? max(0, (int)($_GET['gateway'] ?? 0)) : 0;
$userRef = $isAdmin ? trim(from_persian_digits((string)($_GET['user'] ?? ''))) : '';

[$scope, $params] = balegw_scope_sql($me, 'm');
$where = [$scope, 'm.created_at >= ?', 'm.created_at < ? + INTERVAL 1 DAY'];
array_push($params, $from, $to);
$add = static function (string $sql, mixed $value) use (&$where, &$params): void { $where[] = $sql; $params[] = $value; };
if ($status !== '') $add('m.status = ?', $status);
if ($kind !== '') $add('m.kind = ?', $kind);
if ($mobileRaw !== '') $add('m.destination = ?', normalize_msisdn($mobileRaw) ?? $mobileRaw);
if ($sendId > 0) $add('m.send_id = ?', $sendId);
if ($gatewayId > 0) $add('m.gateway_id = ?', $gatewayId);
// A name nobody has matches nothing, rather than everything.
if ($userRef !== '') $add('m.user_id = ?', backend_find_user_id_by_username($userRef) ?? (ctype_digit($userRef) ? (int)$userRef : 0));
$whereSql = implode(' AND ', $where);

$gateways = $isAdmin ? array_column(balegw_list(), null, 'id') : [];
$gatewayName = static fn(int $id): string => isset($gateways[$id]) ? (string)$gateways[$id]['name'] : '#' . $id;
$num = static fn($v): string => to_persian_digits(number_format((int)$v));

if (($_GET['export'] ?? '') === 'csv') {
    $st = db()->prepare("SELECT m.*, s.source FROM ellsms_bale_messages m JOIN ellsms_bale_sends s ON s.id = m.send_id WHERE {$whereSql} ORDER BY m.id DESC LIMIT 200000");
    $st->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bale-report-' . $from . '_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['زمان', 'گیرنده', 'نوع', 'منبع', 'متن', 'وضعیت', 'خطا', 'هزینه (ریال)'], $isAdmin ? ['کاربر', 'سرویس‌دهنده', 'شناسه‌ی سرویس‌دهنده'] : []), ',', '"', '');
    $names = [];
    foreach ($st as $r) {
        $uid = (int)$r['user_id'];
        if ($isAdmin) $names[$uid] ??= backend_usernames_by_ids([$uid])[$uid] ?? '#' . $uid;
        fputcsv($out, csv_safe_row(array_merge([jdate((string)$r['created_at']), $r['destination'], BALEGW_KINDS[$r['kind']], BALEGW_SOURCES[$r['source']] ?? $r['source'], $r['content'],
            BALEGW_STATUSES[$r['status']], (string)$r['error'], $r['cost_credits']], $isAdmin ? [$names[$uid], $gatewayName((int)$r['gateway_id']), (string)$r['provider_message_id']] : [])), ',', '"', '');
    }
    exit;
}

$columns = "COUNT(*) total, COALESCE(SUM(m.status = 'accepted'), 0) accepted, COALESCE(SUM(m.status = 'failed'), 0) failed, COALESCE(SUM(m.status = 'unknown'), 0) unknown_count,
            COALESCE(SUM(m.status IN ('queued','sending')), 0) waiting, COALESCE(SUM(m.cost_credits), 0) cost";
$st = db()->prepare("SELECT {$columns} FROM ellsms_bale_messages m WHERE {$whereSql}");
$st->execute($params);
$sum = $st->fetch();
$breakdown = static function (string $column) use ($columns, $whereSql, $params): array {
    $st = db()->prepare("SELECT m.{$column} id, {$columns} FROM ellsms_bale_messages m WHERE {$whereSql} GROUP BY m.{$column} ORDER BY total DESC LIMIT 200");
    $st->execute($params);
    return $st->fetchAll();
};
$byUser = $isAdmin ? $breakdown('user_id') : [];
$byGateway = $isAdmin ? $breakdown('gateway_id') : [];

$per = 100;
[$page, $offset] = pager_offset((int)$sum['total'], $per);
$st = db()->prepare("SELECT m.*, s.source, s.status send_status FROM ellsms_bale_messages m JOIN ellsms_bale_sends s ON s.id = m.send_id
                     WHERE {$whereSql} ORDER BY m.id DESC LIMIT {$per} OFFSET {$offset}");
$st->execute($params);
$rows = $st->fetchAll();
$names = $isAdmin ? backend_usernames_by_ids(array_merge(array_column($rows, 'user_id'), array_column($byUser, 'id'))) : [];
$userName = static fn(int $id): string => $names[$id] ?? '#' . $id;
$query = array_filter(array_diff_key($_GET, ['page' => 1, 'export' => 1]), static fn($v): bool => is_scalar($v) && (string)$v !== '');
$badge = static fn(string $s): string => '<span class="badge badge-' . ['queued' => 'pending', 'sending' => 'processing', 'accepted' => 'sent', 'failed' => 'failed', 'unknown' => 'unknown', 'cancelled' => 'off'][$s] . '">' . e(BALEGW_STATUSES[$s]) . '</span>';

require __DIR__ . '/../app/views/header.php';
$summaryTable = static function (string $title, string $head, string $param, array $list, callable $name, callable $value) use ($query, $num): void { ?>
  <div class="card" style="margin-top:18px">
    <h2><?= e($title) ?></h2>
    <div class="table-wrap"><table>
      <tr><th><?= e($head) ?></th><th>کل</th><th>ارسال‌شده</th><th>ناموفق</th><th>نامشخص</th><th>در صف</th><th>هزینه (ریال)</th></tr>
      <?php foreach ($list as $r): ?>
        <tr><td><a href="/bale-report.php?<?= e(http_build_query([$param => $value((int)$r['id'])] + $query)) ?>"><?= e($name((int)$r['id'])) ?></a></td>
          <?php foreach (['total', 'accepted', 'failed', 'unknown_count', 'waiting', 'cost'] as $c): ?><td class="num"><?= $num($r[$c]) ?></td><?php endforeach; ?></tr>
      <?php endforeach; ?>
      <?php if (!$list): ?><tr><td colspan="7" class="empty">موردی نیست.</td></tr><?php endif; ?>
    </table></div>
  </div>
<?php };
?>
<div class="card">
  <h2>گزارش Bale</h2>
  <p class="hint">پیام‌هایی که به پیام‌رسان Bale گیرنده فرستاده شده‌اند. «ارسال شد» یعنی سرویس Bale پیام را پذیرفته است؛ گزارش تحویل و خوانده‌شدن برای Bale وجود ندارد.
    پیام ناموفق هزینه ندارد. کد تایید پس از ارسال در گزارش پنهان می‌شود.</p>
  <form method="get" class="toolbar">
    <label>از <?= jalali_date_select('from', $from, 0, 3) ?></label>
    <label>تا <?= jalali_date_select('to', $to, 0, 3) ?></label>
    <?php if ($isAdmin): ?>
      <label>کاربر <input type="text" name="user" class="ltr" value="<?= e($userRef) ?>" placeholder="نام کاربری"></label>
      <label>سرویس‌دهنده <select name="gateway"><option value="">همه</option>
        <?php foreach ($gateways as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)$g['id'] === $gatewayId ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></label>
    <?php endif; ?>
    <label>نوع <select name="kind"><option value="">همه</option><?php foreach (BALEGW_KINDS as $k => $l): ?><option value="<?= $k ?>"<?= $k === $kind ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label>وضعیت <select name="status"><option value="">همه</option><?php foreach (BALEGW_STATUSES as $k => $l): ?><option value="<?= $k ?>"<?= $k === $status ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label>شماره‌ی گیرنده <input type="text" name="mobile" class="ltr" value="<?= e($mobileRaw) ?>"></label>
    <button class="btn btn-primary">نمایش</button>
    <a class="btn" href="/bale-report.php?<?= e(http_build_query(['export' => 'csv'] + $query)) ?>">دریافت CSV</a>
  </form>
  <?php if ($sendId > 0): ?><p class="hint">فقط ارسال شماره‌ی <?= to_persian_digits((string)$sendId) ?> — <a href="/bale-report.php">همه‌ی پیام‌ها</a></p><?php endif; ?>
  <div class="grid grid-4">
    <div class="stat"><div class="stat-label">کل پیام‌ها</div><div class="stat-value"><?= $num($sum['total']) ?></div></div>
    <div class="stat"><div class="stat-label">ارسال‌شده</div><div class="stat-value"><?= $num($sum['accepted']) ?></div><div class="stat-foot">در صف: <?= $num($sum['waiting']) ?></div></div>
    <div class="stat"><div class="stat-label">ناموفق / نامشخص</div><div class="stat-value"><?= $num($sum['failed']) ?> / <?= $num($sum['unknown_count']) ?></div></div>
    <div class="stat"><div class="stat-label">هزینه (ریال)</div><div class="stat-value"><?= $num($sum['cost']) ?></div></div>
  </div>
</div>

<?php if ($isAdmin) {
    $summaryTable('بر اساس کاربر', 'کاربر', 'user', $byUser, $userName, $userName);
    $summaryTable('بر اساس سرویس‌دهنده', 'سرویس‌دهنده', 'gateway', $byGateway, $gatewayName, static fn(int $id): int => $id);
} ?>

<div class="card" style="margin-top:18px">
  <h2>پیام‌ها</h2>
  <div class="table-wrap">
  <table>
    <tr><th>زمان</th><?php if ($isAdmin): ?><th>کاربر</th><th>سرویس‌دهنده</th><?php endif; ?><th>گیرنده</th><th>نوع</th><th>منبع</th><th>متن</th><th>وضعیت</th><th>هزینه (ریال)</th><th>ارسال</th></tr>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="num"><?= jdate((string)$r['created_at']) ?></td>
        <?php if ($isAdmin): ?><td><?= e($userName((int)$r['user_id'])) ?></td><td><?= e($gatewayName((int)$r['gateway_id'])) ?></td><?php endif; ?>
        <td class="msisdn"><?= e((string)$r['destination']) ?></td>
        <td><?= e(BALEGW_KINDS[$r['kind']]) ?></td>
        <td><?= e(BALEGW_SOURCES[$r['source']] ?? $r['source']) ?></td>
        <td class="msg-preview" title="<?= e((string)$r['content']) ?>"><?= e(mb_strimwidth((string)$r['content'], 0, 50, '…')) ?></td>
        <td style="min-width:220px"><?= $badge((string)$r['status']) ?><?php if ($r['error'] !== null && $r['error'] !== ''): ?> <span class="muted"><?= e($isAdmin ? (string)$r['error'] : balegw_public_error((string)$r['error'])) ?></span><?php endif; ?>
          <?php if ($isAdmin && $r['status'] === 'unknown'): ?>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="back" value="<?= e(http_build_query($query)) ?>">
              <button class="btn btn-sm" name="do" value="refund" onclick="return confirm('پیام ارسال نشده بود و هزینه برگردد؟')">ارسال نشده (بازگشت هزینه)</button></form>
          <?php endif; ?></td>
        <td class="num"><?= $num($r['cost_credits']) ?></td>
        <td style="white-space:nowrap"><a href="/bale-report.php?<?= e(http_build_query(['send' => (int)$r['send_id']] + $query)) ?>">#<?= to_persian_digits((string)$r['send_id']) ?></a>
          <?php if ($r['status'] === 'queued'): ?>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['send_id'] ?>"><input type="hidden" name="back" value="<?= e(http_build_query($query)) ?>">
              <button class="btn btn-sm btn-danger" name="do" value="cancel" onclick="return confirm('همه‌ی پیام‌های باقی‌مانده‌ی این ارسال لغو شوند؟')">لغو</button></form>
          <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="<?= $isAdmin ? 10 : 8 ?>" class="empty">در این بازه پیامی به Bale ارسال نشده است.</td></tr><?php endif; ?>
  </table>
  </div>
  <?= pager_links($page, pager_pages((int)$sum['total'], $per), $query, 'page', (int)$sum['total']) ?>
</div>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
