<?php
/**
 * «لیست پیام‌های ارسالی» — every sent message in one list, whatever sent it (direct, API, scheduled,
 * autoreply, p2p, smart, gradual), one row per recipient, with a detail drawer per message.
 * The data and its merging live in app/Reports/SentMessages.php; this page only renders.
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Reports/SentMessages.php';
require_once __DIR__ . '/../app/Reports/SendRequests.php';
require_once __DIR__ . '/../app/views/panel-icons.php'; // the lazily loaded parts' empty states run before header.php
$me = require_login();
$pageTitle = 'لیست پیام‌های ارسالی';
$active = 'reports';

if (!is_admin()) {
    require_permission(Permissions::REPORTS_VIEW);
}
// Admin "delete message" (app/HiddenMessages.php): a removed message is left out of every query below
// for the customer; an admin still sees it, badged, with a restore button.
hidden_messages_handle_post();
$hideRemoved = hidden_messages_apply_to_viewer();

// "CSV export" (app/Reports/ExportJobs.php): queues the report as it is filtered right now — the
// filters ride in the form's action URL, so they are the same $_GET the page itself reads — and
// export-worker prepares the file in the background. At most a few open exports per account.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'export') {
    csrf_check();
    $open = db()->prepare("SELECT COUNT(*) FROM ellsms_report_exports WHERE user_id = ? AND status IN ('queued','processing')");
    $open->execute([(int)$me['id']]);
    if ((int)$open->fetchColumn() >= REPORT_EXPORT_MAX_OPEN_PER_USER) {
        flash('error', 'چند خروجی شما هنوز در حال آماده‌سازی است؛ پس از آماده شدن آن‌ها دوباره درخواست کنید.');
    } else {
        // The export knows the statuses pending/sent/delivered/failed; «در صف» is its «pending».
        $exportQuery = $_GET;
        $exportQuery['status'] = ['queued' => 'pending'][$_GET['status'] ?? ''] ?? ($_GET['status'] ?? '');
        $exportFilters = report_export_filters_from_request($me, $exportQuery, is_admin());
        $exportId = report_export_queue((int)($me['organization_id'] ?? 0), (int)$me['id'], $exportFilters,
            'report-' . $exportFilters['from'] . '-to-' . $exportFilters['to'] . '.csv');
        audit((int)$me['id'], 'report_export_request', 'export_id=' . $exportId);
        flash('success', 'خروجی در صف آماده‌سازی قرار گرفت؛ پس از آماده شدن از همین صفحه دانلود کنید.');
    }
    redirect('/messages/reports/exports');
}

$isAdmin = is_admin();
// One list with «نوع درخواست» tabs under the summary cards. «همه پیام‌ها» holds one-to-many messages with
// every other message, one row per recipient; the «پیامک انبوه» tab shows those sends one row per SEND
// instead (app/Reports/SendRequests.php).
// ?view=requests (an earlier link) means the same.
if (($_GET['view'] ?? '') === 'requests' && ($_GET['type'] ?? '') === '') $_GET['type'] = 'onetomany';
unset($_GET['view']);
// Delivery states only for admins and customers on delivery-based billing (delivery_status_visible()).
$showDelivery = sent_report_show_delivery(delivery_status_visible($me));
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
$f = sent_report_filters($_GET, $isAdmin, $today);
$view = $f['type'] === 'onetomany' && $f['group'] === null ? 'requests' : 'messages';
// The per-send view lists every one-to-many kind (composer / API, large, gradual, scheduled).
$fReq = ['type' => ''] + $f;
$scope = dashboard_scope_user_ids($me);
$showUser = $isAdmin || ($scope !== null && count($scope) > 1);
$statuses = sent_report_statuses();
$canHide = $isAdmin && hidden_messages_available();
// The filters every link keeps — only these, so paging parameters (this page's cursor, or an old
// bookmark's before_id / gw_page) never ride along into a filter link or the export.
$filterKeys = ['group', 'user_id', 'vip', 'ref', 'sender', 'dest', 'q', 'type', 'status', 'from_y', 'from_m', 'from_d', 'to_y', 'to_m', 'to_d', 'from_time', 'to_time', 'per_page'];
$filterQuery = array_filter(array_intersect_key($_GET, array_flip($filterKeys)), static fn($v) => is_scalar($v) && $v !== '');

if ($view === 'requests' && lazy_part_begin('summary')) {
    $s = send_requests_summary($fReq, $scope, $hideRemoved);
    $pct = static fn(int $v): string => $s['total'] > 0 ? ' · ' . to_persian_digits((string)round($v / $s['total'] * 100)) . '٪' : '';
    ?>
<div class="report-stats">
  <div class="stat stat-accent"><div class="stat-label">تعداد ارسال‌ها</div><div class="stat-value"><?= to_persian_digits(number_format($s['requests'])) ?></div><div class="stat-meta">درخواست ارسال</div></div>
  <div class="stat"><div class="stat-label">کل شماره‌ها</div><div class="stat-value"><?= to_persian_digits(number_format($s['total'])) ?></div><div class="stat-meta">گیرنده</div></div>
  <div class="stat"><div class="stat-label">ارسال‌شده</div><div class="stat-value req-ok-text"><?= to_persian_digits(number_format($s['ok'])) ?></div><div class="stat-meta">پیام<?= $pct($s['ok']) ?></div></div>
  <div class="stat"><div class="stat-label">ناموفق</div><div class="stat-value req-fail-text"><?= to_persian_digits(number_format($s['failed'])) ?></div><div class="stat-meta">پیام<?= $pct($s['failed']) ?></div></div>
  <?php if ($s['queued'] > 0): ?><div class="stat"><div class="stat-label">در صف ارسال</div><div class="stat-value"><?= to_persian_digits(number_format($s['queued'])) ?></div><div class="stat-meta">پیام<?= $pct($s['queued']) ?></div></div><?php endif; ?>
</div>
<?php
    exit;
}

if ($view === 'requests' && lazy_part_begin('list')) {
    $total = send_requests_count($fReq, $scope, $hideRemoved);
    [$page, $offset] = pager_offset($total, $f['per_page']);
    $rows = send_requests_page($fReq, $scope, $hideRemoved, $offset, $f['per_page']);
    $num = static fn(int $v): string => to_persian_digits(number_format($v));
    $maySend = $isAdmin || has_permission((int)$me['id'], (int)($me['organization_id'] ?? 0), Permissions::MESSAGES_SEND);
    ?>
<div class="card report-list req-list">
  <div class="table-wrap"><table data-cards class="report-table req-table">
    <thead><tr>
      <th>ردیف</th><th>شناسه ارسال</th><th>فرستنده</th><?php if ($showUser): ?><th>نام کاربری</th><?php endif; ?>
      <th>متن / عنوان</th><th>توضیحات ارسال</th><th>نوع درخواست</th><th>فرمت</th><th>تاریخ ارسال</th><th>وضعیت</th><th><span class="sr-only">جزئیات</span></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $n => $r):
        if ($r['link'] === null) {
            // The recipients of this send: the per-recipient list, filtered to it, on its day.
            $day = (new DateTimeImmutable((string)$r['sort_time'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tehran'));
            [$jy, $jm, $jd] = gregorian_to_jalali((int)$day->format('Y'), (int)$day->format('n'), (int)$day->format('j'));
            $r['link'] = '/reports.php?' . http_build_query(['group' => $r['group'], 'from_y' => $jy, 'from_m' => $jm, 'from_d' => $jd, 'to_y' => $jy, 'to_m' => $jm, 'to_d' => $jd]);
        }
        $shares = send_requests_shares($r['total'], $r['ok_count'], $r['failed_count'], $r['queued_count']);
        $title = $r['source'] === 'bulk' && trim((string)$r['title']) !== '' ? (string)$r['title'] : ''; ?>
      <tr class="is-clickable" tabindex="0" data-href="<?= e($r['link']) ?>">
        <td class="num"><?= to_persian_digits((string)($offset + $n + 1)) ?></td>
        <td class="ltr report-ref"><?= e($r['ref']) ?></td>
        <td class="msisdn"><?= e(shared_line_mask((string)$r['originator'], $isAdmin)) ?: '—' ?></td>
        <?php if ($showUser): ?><td><?= e($r['username']) ?><?= $isAdmin && $r['vip'] ? ' ' . vip_badge() : '' ?></td><?php endif; ?>
        <td class="req-text" dir="auto"><div class="req-text-box">
          <?php if ($title !== ''): ?><span class="req-title"><?= e(mb_strimwidth($title, 0, 48, '…')) ?></span><?php endif; ?>
          <span class="req-body" title="<?= e((string)$r['content']) ?>"><?= (string)$r['content'] !== '' ? e(mb_strimwidth((string)$r['content'], 0, 60, '…')) : '—' ?></span>
        </div></td>
        <td class="req-summary">
          <div class="req-chips">
            <span class="req-chip req-chip-total" title="تعداد شماره‌ها"><?= panel_icon('users') ?><?= $num($r['total']) ?></span>
            <span class="req-chip req-chip-ok" title="ارسال‌شده"><?= panel_icon('check') ?><?= $num($r['ok_count']) ?></span>
            <?php if ($showDelivery && $r['delivered_count'] > 0): ?><span class="req-chip req-chip-delivered" title="تحویل‌شده"><?= panel_icon('send') ?><?= $num($r['delivered_count']) ?></span><?php endif; ?>
            <span class="req-chip req-chip-fail<?= $r['failed_count'] === 0 ? ' is-zero' : '' ?>" title="ناموفق"><?= panel_icon('close') ?><?= $num($r['failed_count']) ?></span>
            <?php if ($r['queued_count'] > 0): ?><span class="req-chip req-chip-queued" title="در صف ارسال"><?= panel_icon('clock') ?><?= $num($r['queued_count']) ?></span><?php endif; ?>
          </div>
          <div class="req-bar" role="img" aria-label="<?= e('ارسال‌شده ' . $shares['ok'] . '٪، ناموفق ' . $shares['failed'] . '٪') ?>">
            <span class="req-bar-ok" style="inline-size:<?= $shares['ok'] ?>%"></span><span class="req-bar-fail" style="inline-size:<?= $shares['failed'] ?>%"></span><span class="req-bar-queued" style="inline-size:<?= $shares['queued'] ?>%"></span>
          </div>
        </td>
        <td><span class="req-type req-type-<?= e($r['type_key']) ?>"><?= e($r['type_label']) ?></span></td>
        <td><?= e($r['format_label']) ?><br><span class="hint"><?= to_persian_digits((string)$r['parts']) ?> پارت</span></td>
        <td class="num req-date"><?= sent_report_datetime((string)$r['sort_time']) ?></td>
        <td><span class="badge badge-<?= e($r['state_class']) ?>"><?= e($r['state_label']) ?></span></td>
        <td><div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
          <a class="btn btn-sm" href="<?= e($r['link']) ?>">جزئیات</a>
          <?php if ($maySend && send_requests_can_cancel($r, (int)$me['id'], $isAdmin)): // the job page cancels and re-checks access ?>
          <form method="post" action="<?= e($r['link']) ?>" onsubmit="return confirm('ارسال <?= e($r['ref']) ?> لغو شود؟ پیامک‌هایی که هنوز ارسال نشده‌اند دیگر ارسال نخواهند شد.');">
            <?= csrf_field() ?>
            <input type="hidden" name="do" value="cancel">
            <button class="btn btn-sm btn-danger" type="submit">لغو</button>
          </form>
          <?php endif; ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
      <tr><td colspan="<?= $showUser ? 11 : 10 ?>" class="empty-cell"><?= panel_empty_state('ارسالی با این فیلترها پیدا نشد', 'بازه‌ی تاریخ را بزرگ‌تر کنید یا فیلترها را تغییر دهید.', null, 'search') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table></div>
  <?= pager_links($page, pager_pages($total, $f['per_page']), $filterQuery, 'page', $total) ?>
</div>
<?php
    exit;
}

if (lazy_part_begin('summary')) {
    $s = sent_report_summary($f, $scope, $hideRemoved, $sParts);
    $cards = $showDelivery ? [
        ''          => ['کل پیام‌ها', 'stat-accent'],
        'delivered' => ['تحویل‌شده', ''],
        'sent'      => ['منتظر گزارش تحویل', ''],
        'failed'    => ['ناموفق', ''],
        'queued'    => ['در صف ارسال', ''],
    ] : [
        ''          => ['کل پیام‌ها', 'stat-accent'],
        'sent'      => ['ارسال‌شده', ''],
        'failed'    => ['ناموفق', ''],
        'queued'    => ['در صف ارسال', ''],
    ];
    if ($s['cancelled'] > 0) $cards['cancelled'] = ['لغوشده', ''];
    if ($s['unknown'] > 0) $cards['unknown'] = ['نامشخص', ''];
    ?>
<div class="report-stats">
  <?php foreach ($cards as $key => [$label, $class]): $value = $key === '' ? $s['total'] : $s[$key]; $partsValue = $key === '' ? $sParts['total'] : $sParts[$key]; $isOn = $f['status'] === $key; ?>
    <a class="stat <?= $class ?><?= $isOn ? ' is-on' : '' ?>" href="?<?= e(http_build_query(array_merge($filterQuery, ['status' => $key]))) ?>"<?= $isOn ? ' aria-current="true"' : '' ?>>
      <div class="stat-label"><?= e($label) ?></div>
      <div class="stat-value"><span class="stat-unit">پارت</span> <?= to_persian_digits(number_format($partsValue)) ?></div>
      <div class="stat-meta"><span class="report-parts"><?= to_persian_digits(number_format($value)) ?> پیام</span><?php if ($key !== '' && $s['total'] > 0): ?> · <?= to_persian_digits((string)round($value / $s['total'] * 100)) ?>٪<?php endif; ?></div>
    </a>
  <?php endforeach; ?>
</div>
<?php
    exit;
}

if (lazy_part_begin('list')) {
    // Numbered pages. «بعدی» also carries the last row's keyset cursor, so walking forward is an
    // index seek at any depth; a page opened by its number (or a stale link, clamped to the last
    // page) is read by position instead — see sent_report_page().
    $total = sent_report_count($f, $scope, $hideRemoved);
    [$page, $offset] = pager_offset($total, $f['per_page']);
    $cursor = (string)($_GET['cursor'] ?? '');
    $useCursor = $cursor !== '' && $page > 1 && $page === pager_page();
    $result = sent_report_page($f, $scope, $hideRemoved, $useCursor ? $cursor : null, $offset, $total);
    $rows = $result['rows'];
    // «شناسه‌ی API»: the id POST /api/v1/messages returned, for rows sent that way (app/ApiMessageIds.php).
    $apiIds = api_message_ids_for_attempts(array_map(static fn(array $r): int => (int)$r['id'], array_filter($rows, static fn(array $r): bool => $r['source'] === 'attempt')));
    $hidden = [];
    if ($canHide) {
        foreach (['bulk' => 'bulk_job', 'attempt' => 'attempt', 'legacy' => 'outbound'] as $source => $hiddenSource) {
            $ids = array_map(static fn(array $r): int => $source === 'bulk' ? (int)$r['job_id'] : (int)$r['id'], array_filter($rows, static fn(array $r): bool => $r['source'] === $source));
            $hidden[$source] = hidden_messages_lookup($hiddenSource, $ids);
        }
    }
    ?>
<div class="card report-list">
  <div class="table-wrap"><table data-cards class="report-table">
    <thead><tr>
      <th>ردیف</th><th>شناسه</th><th>فرستنده</th><?php if ($showUser): ?><th>نام کاربری</th><?php endif; ?><th>اپراتور</th>
      <th>گیرنده</th><th>محتوا</th><th>فرمت</th><th>تعداد پارت</th><th>نوع درخواست</th><th>زمان درخواست</th><?php if ($showDelivery): ?><th>زمان تحویل</th><?php endif; ?><th>وضعیت</th><th><span class="sr-only">جزئیات</span></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $n => $r):
        $isHidden = $canHide && isset($hidden[$r['source']][$r['source'] === 'bulk' ? (int)$r['job_id'] : (int)$r['id']]); ?>
      <tr data-detail="<?= e($r['ref']) ?>" tabindex="0" class="is-clickable<?= $isHidden ? ' is-hidden-row' : '' ?><?= $isAdmin && $r['vip'] ? ' row-vip' : '' ?>">
        <td class="num"><?= to_persian_digits((string)($offset + $n + 1)) ?></td>
        <td class="ltr report-ref"><?= e($r['ref']) ?><?php if ($r['source'] === 'attempt' && isset($apiIds[(int)$r['id']])): ?><br><span class="report-api-id" title="شناسه‌ی API — همان id پاسخ ارسال">API <?= e($apiIds[(int)$r['id']]) ?></span><?php endif; ?></td>
        <td class="msisdn"><?= e(shared_line_mask((string)$r['originator'], $isAdmin)) ?: '—' ?></td>
        <?php if ($showUser): ?><td><?= e($r['username']) ?><?= $isAdmin && $r['vip'] ? ' ' . vip_badge() : '' ?><?php if ($isAdmin && $r['for_users'] !== []): ?><br><span class="report-for"><?= e(system_message_users_text($r['for_users'])) ?></span><?php endif; ?></td><?php endif; ?>
        <td><?= operator_label($r['operator_code'], $r['operator_name'], 18) ?></td>
        <td class="msisdn"><?= e($r['destination_display']) ?></td>
        <td class="msg-preview" dir="auto"><?= (string)$r['content'] !== '' ? e(mb_strimwidth((string)$r['content'], 0, 48, '…')) : '—' ?><?= $isHidden ? ' ' . hidden_messages_badge() : '' ?></td>
        <td class="ltr"><?= e($r['format']) ?></td>
        <td class="num"><?= to_persian_digits((string)$r['parts']) ?></td>
        <td><?= e($r['type_label']) ?></td>
        <td class="num"><?= sent_report_datetime($r['requested_at']) ?></td>
        <?php if ($showDelivery): ?><td class="num"><?= !empty($r['delivered_at']) ? sent_report_datetime($r['delivered_at']) : '—' ?></td><?php endif; ?>
        <td><span class="badge badge-<?= e(sent_report_status_class($r['report_status'])) ?>"><?= e($r['status_label']) ?></span></td>
        <td><button type="button" class="icon-button report-eye" data-detail="<?= e($r['ref']) ?>" aria-label="جزئیات پیام <?= e($r['ref']) ?>" title="جزئیات"><?= panel_icon('eye') ?></button></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
      <tr><td colspan="<?= ($showUser ? 14 : 13) - ($showDelivery ? 0 : 1) ?>" class="empty-cell"><?= panel_empty_state('پیامی با این فیلترها پیدا نشد', 'بازه‌ی تاریخ را بزرگ‌تر کنید یا فیلترها را تغییر دهید.', null, 'search') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table></div>
  <?= pager_links($page, pager_pages($total, $f['per_page']), $filterQuery, 'page', $total, '', $result['next'] !== null ? [$page + 1 => ['cursor' => $result['next']]] : []) ?>
</div>
<?php
    exit;
}

if (lazy_part_begin('detail')) {
    $m = sent_report_find((string)($_GET['m'] ?? ''), $scope, $hideRemoved, $isAdmin);
    require __DIR__ . '/../app/views/sent_message_detail.php';
    exit;
}

$users = $isAdmin ? backend_list_users_summary() : [];
// The export reads its window from the URL like the list does; the dates on screen (today by
// default, or a content search's narrowed window) go into it explicitly so the file matches.
$exportQuery = $filterQuery;
foreach (['from' => $f['from'], 'to' => $f['to']] as $name => $ymd) {
    [$jy, $jm, $jd] = gregorian_to_jalali(...array_map('intval', explode('-', $ymd)));
    [$exportQuery["{$name}_y"], $exportQuery["{$name}_m"], $exportQuery["{$name}_d"]] = [$jy, $jm, $jd];
}
$extraStyles = ['/assets/css/reports.css'];
require __DIR__ . '/../app/views/header.php';
?>
<div class="report-head">
  <?php if ($view === 'requests'): ?>
  <p class="hint">ارسال‌های پیامک انبوه (یک متن به بیش از یک شماره — از «ارسال پیامک»، وب‌سرویس، زمان‌بندی یا ارسال تدریجی)، هر ارسال در یک ردیف؛ در «توضیحات ارسال» تعداد شماره‌ها، ارسال‌شده‌ها و ناموفق‌ها را می‌بینید. برای دیدن تک‌تک شماره‌ها روی ردیف بزنید. برای دیدن همه‌ی پیام‌ها زبانه‌ی «همه پیام‌ها» را بزنید.</p>
  <?php else: ?>
  <p class="hint">همه‌ی پیام‌های ارسالی — عادی، API، پیامک انبوه، زمان‌بندی‌شده، منشی و ارسال‌های حجیم — در یک فهرست؛ برای دیدن گزارش کامل هر پیام روی ردیف آن بزنید. با زبانه‌های زیر کارت‌ها فقط پیام‌های یک نوع درخواست را ببینید؛ در زبانه‌ی «پیامک انبوه» هر ارسالِ یک متن به چند شماره در یک ردیف نمایش داده می‌شود.</p>
  <?php endif; ?>
  <div class="report-head-links">
    <a class="btn btn-sm btn-ghost" href="/reports-bulk.php">خلاصه‌ی ارسال‌های حجیم</a>
    <a class="btn btn-sm btn-ghost" href="/schedules.php">زمان‌بندی‌ها</a>
    <a class="btn btn-sm btn-ghost" href="/messages/reports/exports">خروجی‌های قبلی</a>
  </div>
</div>

<?php if ($view === 'messages' && $f['group'] !== null): ?>
<p class="flash flash-info report-notice">فقط گیرندگانِ یک ارسال نمایش داده می‌شوند. <a href="/reports.php?type=onetomany">بازگشت به ارسال‌های پیامک انبوه</a> · <a href="/reports.php">همه‌ی پیام‌ها</a></p>
<?php endif; ?>
<?php if ($f['type'] === 'system'): $systemLine = system_account_line(); ?>
<p class="flash flash-info report-notice">کدهای ورود به پنل و هشدارهای اعتبار کم؛ فقط مدیر این زبانه را می‌بیند. از «حساب سامانه» ارسال می‌شوند (اعتبار: <?= to_persian_digits(number_format(wallet_balance(SYSTEM_ACCOUNT_ID)['available'])) ?> ریال · خط: <bdi class="ltr"><?= e($systemLine ?? '—') ?></bdi>). پیامک‌های قبل از راه‌اندازی این حساب با نام همان مشتری آمده‌اند. <a href="/admin/system-account">حساب پیامک سامانه</a></p>
<?php endif; ?>
<form method="get" class="card report-filters" aria-label="فیلتر پیام‌ها">
  <?php if ($view === 'messages' && $f['group'] !== null): ?><input type="hidden" name="group" value="<?= e((string)($_GET['group'] ?? '')) ?>"><?php endif; ?>
  <?php if ($f['type'] !== ''): ?><input type="hidden" name="type" value="<?= e($f['type']) ?>"><?php endif; ?>
  <div class="report-filter-grid">
    <?php if ($isAdmin): ?>
    <label>نام مشتری
      <select name="user_id">
        <option value="0">همه</option>
        <?= system_account_option($f['user_id']) ?>
        <?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"<?= $f['user_id'] === (int)$u['id'] ? ' selected' : '' ?>><?= e((vip_is((int)$u['id']) ? '★ ' : '') . $u['username']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <?= vip_filter_select($f['vip']) ?>
    <?php endif; ?>
    <label>شناسه پیام
      <input type="text" name="ref" value="<?= e($f['ref']) ?>" class="ltr" placeholder="شناسه‌ی پیام یا شناسه‌ی سرویس‌دهنده" autocomplete="off">
    </label>
    <label>فرستنده
      <input type="text" name="sender" value="<?= e($f['sender']) ?>" class="ltr" inputmode="numeric" placeholder="500045…" autocomplete="off">
    </label>
    <?php if ($view === 'messages'): ?>
    <label>گیرنده
      <input type="text" name="dest" value="<?= e($f['dest']) ?>" class="ltr" inputmode="numeric" placeholder="98912…" autocomplete="off">
    </label>
    <?php endif; ?>
    <label class="report-filter-wide">متن پیام
      <input type="text" name="q" value="<?= e($f['q']) ?>" placeholder="بخشی از متن پیام">
      <span class="hint">جست‌وجوی متن حداکثر در بازه‌ی <?= to_persian_digits((string)SENT_REPORT_TEXT_SEARCH_MAX_DAYS) ?> روزه انجام می‌شود.</span>
    </label>
    <?php if ($view === 'messages'): ?>
    <label>وضعیت
      <select name="status">
        <option value="">همه</option>
        <?php foreach ($statuses as $key => $label): ?><option value="<?= e($key) ?>"<?= $f['status'] === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
      </select>
    </label>
    <?php endif; ?>
    <label>از تاریخ <?= jalali_date_select('from', $f['from']) ?></label>
    <label>از ساعت <input type="time" name="from_time" value="<?= e($f['from_time']) ?>" class="ltr"></label>
    <label>تا تاریخ <?= jalali_date_select('to', $f['to']) ?></label>
    <label>تا ساعت <input type="time" name="to_time" value="<?= e($f['to_time']) ?>" class="ltr"></label>
    <label>تعداد در صفحه
      <select name="per_page"><?php foreach (SENT_REPORT_PER_PAGE as $n): ?><option value="<?= $n ?>"<?= $f['per_page'] === $n ? ' selected' : '' ?>><?= to_persian_digits((string)$n) ?></option><?php endforeach; ?></select>
    </label>
  </div>
  <?php if ($f['notice'] !== ''): ?><p class="flash flash-info report-notice"><?= e($f['notice']) ?></p><?php endif; ?>
  <div class="report-actions">
    <button class="btn btn-primary"><?= panel_icon('search') ?> جستجو</button>
    <a class="btn btn-ghost" href="/reports.php">پاک کردن فیلترها</a>
    <?php if ($view === 'messages'): ?><button class="btn" form="reportExportForm"><?= panel_icon('download') ?> دانلود</button><?php endif; ?>
  </div>
</form>
<form method="post" action="?<?= e(http_build_query($exportQuery)) ?>" id="reportExportForm" hidden>
  <?= csrf_field() ?>
  <input type="hidden" name="do" value="export">
</form>

<?= lazy_part_placeholder('summary', 110, shape: 'stats') ?>
<?php
// «نوع درخواست» as tabs under the summary cards: «همه پیام‌ها» (one-to-many messages included, one row
// per recipient) and one tab per request type; «پیامک انبوه» lists those sends one row per send.
$tabBase = array_diff_key($filterQuery, ['type' => 1, 'status' => 1, 'group' => 1]);
$tabs = ['' => 'همه پیام‌ها'] + ['onetomany' => 'پیامک انبوه'] + array_diff_key(sent_report_types($isAdmin), ['onetomany' => 1]);
?>
<nav class="req-tabs" aria-label="نوع درخواست">
  <?php foreach ($tabs as $key => $label): $on = $f['type'] === (string)$key; ?>
  <a class="req-tab<?= $on ? ' is-on' : '' ?>" href="/reports.php<?= ($q = http_build_query(array_merge($tabBase, $key === '' ? [] : ['type' => $key]))) !== '' ? '?' . e($q) : '' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= e($label) ?><?php if ($key === 'onetomany'): ?> <span class="req-tab-hint">هر ارسال یک ردیف</span><?php endif; ?></a>
  <?php endforeach; ?>
</nav>
<?= lazy_part_placeholder('list', 420, shape: 'table') ?>

<dialog class="report-drawer" id="reportDrawer" aria-label="جزئیات پیام">
  <div class="report-drawer-bar"><button type="button" class="icon-button" data-drawer-close aria-label="بستن"><?= panel_icon('close') ?></button></div>
  <div class="report-drawer-body"></div>
</dialog>
<script src="<?= e(asset_url('/assets/js/report-detail.js')) ?>" defer></script>
<?php if ($view === 'requests'): ?>
<script>
// A send's row opens its recipients (the list is a lazily loaded part, so the handler is delegated).
(function () {
  function rowOf(e) { return e.target.closest('a,button') ? null : e.target.closest('.req-table tr[data-href]'); }
  document.addEventListener('click', function (e) { var tr = rowOf(e); if (tr) location.href = tr.dataset.href; });
  document.addEventListener('keydown', function (e) { var tr = e.key === 'Enter' ? rowOf(e) : null; if (tr) location.href = tr.dataset.href; });
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
