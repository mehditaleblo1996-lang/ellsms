<?php
/**
 * ELLSMS — «ریز مصرف» (app/UsageReport.php, docs/usage.md): what the account's credit was spent on in one
 * Jalali month, per service, with the past months beside it; and, in the second tab, every increase and
 * decrease of the balance that month. An admin picks any account; everyone else sees their own. Read-only.
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/UsageReport.php';
$me = require_login();
$isAdmin = $me['role'] === 'admin';
$pageTitle = 'ریز مصرف';
$active = 'usage';
$extraStyles = ['/assets/css/usage.css'];

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
[$jy, $jm] = usage_requested_month($_GET, $now);
[$cy, $cm] = statement_jalali_month($now);
$isCurrent = $jy === $cy && $jm === $cm;
$tab = ($_GET['tab'] ?? '') === 'money' ? 'money' : 'usage';

$userId = (int)$me['id'];
$username = '';
if ($isAdmin) {
    $userId = max(0, (int)from_persian_digits((string)($_GET['user_id'] ?? '')));
    $username = trim((string)($_GET['username'] ?? ''));
    if ($username !== '') {
        $userId = max(0, (int)financial_log_username_id(['user_id' => 0, 'username' => $username]));
        if ($userId === 0) flash('error', 'کاربری با این نام کاربری پیدا نشد.');
    }
}
$who = $isAdmin && $userId > 0 ? ['user_id' => $userId] : [];
$link = static fn(int $y, int $m, string $t, array $more = []): string
    => '/usage.php?' . http_build_query(['y' => $y, 'm' => $m] + ($t === 'money' ? ['tab' => $t] : []) + $who + $more);
$fa = static fn(int $v): string => to_persian_digits(number_format($v));
$signed = static fn(int $v): string => ($v < 0 ? '−' : '') . to_persian_digits(number_format(abs($v)));
$services = usage_services();
$sources = usage_sources();

/* The archive of past months. Its first opening may have to read a year of a large ledger, so it loads
   on its own and never holds the page back. */
if ($userId > 0 && lazy_part_begin('history')) {
    $history = usage_history($userId, $now);
    $columns = array_filter($services, static fn(string $k): bool => array_filter($history, static fn(array $h): bool => isset($h['services'][$k])) !== [], ARRAY_FILTER_USE_KEY);
    $max = max(1, ...array_map(static fn(array $h): int => $h['net'], $history ?: [['net' => 1]]));
    ?>
    <div class="card">
      <h2>ماه‌های قبل</h2>
      <p class="hint">مصرف هر ماه شمسی از صفر شروع می‌شود و ماه‌های قبل همین‌جا می‌مانند. روی نام ماه بزنید تا ریز آن را ببینید. مبالغ به ریال و پس از کسر مبالغ برگشتی است.</p>
      <?php if ($columns === []): ?><p class="empty">هنوز مصرفی ثبت نشده است.</p><?php else: ?>
      <div class="table-wrap"><table class="us-history">
        <thead><tr><th>ماه</th><?php foreach ($columns as [$label]): ?><th><?= e($label) ?></th><?php endforeach; ?><th>جمع مصرف</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): $here = $h['jy'] === $jy && $h['jm'] === $jm; ?>
          <tr<?= $here ? ' class="is-selected"' : '' ?>>
            <th scope="row"><a href="<?= e($link($h['jy'], $h['jm'], 'usage')) ?>"<?= $here ? ' aria-current="true"' : '' ?>><?= e($h['label']) ?></a><?= $h['in_progress'] ? ' <span class="hint">تا امروز</span>' : '' ?></th>
            <?php foreach ($columns as $key => $def): $s = $h['services'][$key] ?? null; ?>
              <td class="num"><?php if ($s === null): ?>—<?php else: ?><?= $signed((int)$s['net']) ?><?php if ($s['count'] > 0): ?><small dir="rtl"><?= $fa((int)$s['count']) ?> <?= e($def[2]) ?></small><?php endif; ?><?php endif; ?></td>
            <?php endforeach; ?>
            <td class="num"><strong><?= $signed($h['net']) ?></strong><span class="us-meter" aria-hidden="true"><i style="inline-size:<?= round(100 * max(0, $h['net']) / $max, 1) ?>%"></i></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
    <?php
    exit;
}

$month = $userId > 0 ? usage_month($userId, $jy, $jm) : null;
if ($month !== null) {
    $range = $month['range'];
    [$py, $pm] = $jm === 1 ? [$jy - 1, 12] : [$jy, $jm - 1];
    [$ny, $nm] = $jm === 12 ? [$jy + 1, 1] : [$jy, $jm + 1];
    $first = usage_first_month($userId) ?? [$cy, $cm];
    $hasPrev = $py * 12 + $pm >= $first[0] * 12 + $first[1];
    if ($tab === 'money') {
        $direction = in_array($_GET['direction'] ?? '', ['in', 'out'], true) ? (string)$_GET['direction'] : '';
        [$where, $params] = usage_movements_where($userId, $range, $direction);
        $index = usage_movements_index($where, $params);
        $count = $index['count'];
        $perPage = 50;
        [$page, $offset] = pager_offset($count, $perPage);
        $rows = usage_movements($where, $params, $index, $perPage, $offset);
        $names = system_account_names(backend_usernames_by_ids(financial_log_user_ids($rows)));
        $opening = statement_balance_before($userId, $range['from_utc']);
        $closing = $isCurrent ? wallet_balance($userId)['available'] : statement_balance_before($userId, $range['to_utc']);
        $held = $closing - $opening - $month['in'] + $month['out'];
    }
}

require __DIR__ . '/../app/views/header.php';
?>
<?php if ($isAdmin): ?>
<form method="get" class="card toolbar">
  <label>نام کاربری<input type="text" name="username" value="<?= e($username) ?>" class="ltr"></label>
  <label>User ID<input type="number" name="user_id" value="<?= $userId ?: '' ?>" class="ltr"></label>
  <input type="hidden" name="y" value="<?= $jy ?>"><input type="hidden" name="m" value="<?= $jm ?>">
  <?php if ($tab === 'money'): ?><input type="hidden" name="tab" value="money"><?php endif; ?>
  <button class="btn btn-primary">نمایش</button>
  <?php if ($month === null): ?><p class="hint">برای دیدن ریز مصرف، نام کاربری یا شناسه‌ی حساب را وارد کنید.</p><?php endif; ?>
</form>
<?php endif; ?>

<?php if ($month !== null): ?>
<div class="us-bar">
  <nav class="us-tabs" aria-label="بخش‌های صفحه">
    <a href="<?= e($link($jy, $jm, 'usage')) ?>"<?= $tab === 'usage' ? ' aria-current="page"' : '' ?>><?= panel_icon('chart') ?> ریز مصرف</a>
    <a href="<?= e($link($jy, $jm, 'money')) ?>"<?= $tab === 'money' ? ' aria-current="page"' : '' ?>><?= panel_icon('wallet') ?> گردش حساب</a>
  </nav>
  <div class="us-month">
    <?php if ($hasPrev): ?><a class="btn btn-sm" href="<?= e($link($py, $pm, $tab)) ?>" rel="prev">→ ماه قبل</a><?php endif; ?>
    <form method="get">
      <?php foreach ($who + ($tab === 'money' ? ['tab' => 'money'] : []) as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$v) ?>"><?php endforeach; ?>
      <select name="m" aria-label="ماه"><?php foreach (JALALI_MONTHS as $num => $name): ?><option value="<?= (int)$num ?>"<?= $num === $jm ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select>
      <select name="y" aria-label="سال"><?php for ($y = $cy; $y >= min($first[0], $jy); $y--): ?><option value="<?= $y ?>"<?= $y === $jy ? ' selected' : '' ?>><?= to_persian_digits((string)$y) ?></option><?php endfor; ?></select>
      <button class="btn btn-sm btn-primary">نمایش</button>
    </form>
    <?php if (!$isCurrent): ?><a class="btn btn-sm" href="<?= e($link($ny, $nm, $tab)) ?>" rel="next">ماه بعد ←</a><?php endif; ?>
  </div>
</div>

<?php if ($tab === 'usage'): ?>
<section class="card us-total">
  <div>
    <h2>مصرف <?= e($range['label']) ?></h2>
    <p class="us-figure"><strong class="num"><?= $signed($month['net']) ?></strong> ریال</p>
    <p class="hint"><?= $isCurrent
        ? 'از ۱ ' . e(JALALI_MONTHS[$jm]) . ' تا این لحظه؛ اول ماه بعد دوباره از صفر شروع می‌شود.'
        : 'از ۱ تا ' . to_persian_digits((string)$range['days']) . ' ' . e(JALALI_MONTHS[$jm]) . '.' ?></p>
  </div>
  <dl>
    <div><dt>مبلغ کسرشده</dt><dd class="num"><?= $fa($month['charged']) ?></dd></div>
    <div><dt>برگشت پیام‌های ناموفق و لغوها</dt><dd class="num"><?= $fa($month['refunded']) ?></dd></div>
    <div><dt>اعتبار فعلی</dt><dd class="num"><?= $fa(wallet_balance($userId)['available']) ?></dd></div>
  </dl>
</section>

<section class="card">
  <h2>به تفکیک سرویس</h2>
  <?php
  // SMS and numbers are always listed; Telegram and WhatsApp also for an account that has the service.
  $shown = array_filter($services, static fn(string $k): bool => isset($month['services'][$k]) || in_array($k, ['sms', 'number'], true)
      || ($k === 'telegram' && !$isAdmin && tg_menu_visible($me))
      // app/WhatsApp.php is on the staging branch; the guard can go once it is on main too.
      || ($k === 'whatsapp' && !$isAdmin && function_exists('wa_menu_visible') && wa_menu_visible($me)), ARRAY_FILTER_USE_KEY);
  $positive = max(1, array_sum(array_map(static fn(array $s): int => max(0, $s['net']), $month['services'])));
  ?>
  <div class="us-services">
  <?php foreach ($shown as $key => [$label, $icon, $unit, $colour]): $s = $month['services'][$key] ?? null; $share = $s === null ? 0.0 : 100 * max(0, $s['net']) / $positive; ?>
    <details class="us-service<?= $s === null ? ' is-empty' : '' ?>" style="--us-colour:<?= e($colour) ?>"<?= $s !== null && $share >= 50 ? ' open' : '' ?>>
      <summary>
        <span class="us-icon"><?= panel_icon($icon) ?></span>
        <span class="us-name"><?= e($label) ?><small><?= $fa($s['count'] ?? 0) ?> <?= e($unit) ?></small></span>
        <span class="us-share" aria-hidden="true"><i style="inline-size:<?= round($share, 1) ?>%"></i></span>
        <span class="us-percent"><?= to_persian_digits((string)round($share)) ?>٪</span>
        <span class="us-amount"><strong class="num"><?= $signed($s['net'] ?? 0) ?></strong> ریال</span>
      </summary>
      <?php if ($s === null): ?><p class="hint">در این ماه مصرفی نداشته‌اید.</p><?php else: ?>
      <div class="table-wrap"><table>
        <thead><tr><th>بابت</th><th>تعداد</th><th>کسرشده</th><th>برگشتی</th><th>هزینه‌ی خالص</th></tr></thead>
        <tbody>
        <?php foreach ($s['sources'] as $sourceKey => $src): [, $srcLabel, $srcUnit] = $sources[$sourceKey]; ?>
          <tr><td><?= e($srcLabel) ?></td><td><?= $srcUnit === null || $src['count'] === 0 ? '—' : $fa($src['count']) . ' ' . e($srcUnit) ?></td>
            <td class="num"><?= $fa($src['charged']) ?></td><td class="num"><?= $src['refunded'] > 0 ? $fa($src['refunded']) : '—' ?></td>
            <td class="num"><strong><?= $signed($src['charged'] - $src['refunded']) ?></strong></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </details>
  <?php endforeach; ?>
  </div>
  <p class="hint">تعداد، پیام‌هایی است که هزینه‌ی آن‌ها کسر شده؛ هزینه‌ی هر پیامک به اپراتور، زبان و تعداد بخش‌های متن بستگی دارد. مبلغ برگشتی در ماهی حساب می‌شود که به حساب برگشته است.</p>
</section>

<?php if ($month['days'] !== []):
    $dayTotals = array_map('array_sum', $month['days']);
    $peak = max($dayTotals);
    $used = array_filter($services, static fn(string $k): bool => ($month['services'][$k]['charged'] ?? 0) > 0, ARRAY_FILTER_USE_KEY); ?>
<section class="card">
  <h2>مصرف روزانه</h2>
  <p class="hint">مبلغ کسرشده در هر روز (ریال)، پیش از مبالغ برگشتی.</p>
  <?php if (count($used) > 1): ?><ul class="us-legend"><?php foreach ($used as [$label, , , $colour]): ?><li><i style="background:<?= e($colour) ?>"></i><?= e($label) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <div class="us-chart">
    <div class="us-axis num" aria-hidden="true"><span><?= $fa($peak) ?></span><span><?= $fa(intdiv($peak, 2)) ?></span><span>۰</span></div>
    <ol class="us-days">
    <?php for ($d = 1; $d <= $range['days']; $d++): $parts = $month['days'][$d] ?? []; $total = $dayTotals[$d] ?? 0; $dayName = to_persian_digits((string)$d) . ' ' . JALALI_MONTHS[$jm]; ?>
      <li<?= $total > 0 ? ' tabindex="0"' : '' ?>>
        <span class="us-col"><?php foreach ($used as $key => [, , , $colour]): if (($parts[$key] ?? 0) > 0): ?><i style="block-size:<?= round(100 * $parts[$key] / $peak, 2) ?>%;background:<?= e($colour) ?>"></i><?php endif; endforeach; ?></span>
        <span class="us-day"><?= to_persian_digits((string)$d) ?></span>
        <?php if ($total > 0): ?><span class="us-tip"><b><?= e($dayName) ?>: <?= $fa($total) ?> ریال</b><?php if (count($parts) > 1): foreach ($used as $key => [$label]): if (($parts[$key] ?? 0) > 0): ?><span><?= e($label) ?>: <?= $fa($parts[$key]) ?></span><?php endif; endforeach; endif; ?></span><?php endif; ?>
      </li>
    <?php endfor; ?>
    </ol>
  </div>
  <details class="us-daytable"><summary>جدول روزها</summary>
    <div class="table-wrap"><table>
      <thead><tr><th>روز</th><?php foreach ($used as [$label]): ?><th><?= e($label) ?></th><?php endforeach; ?><th>جمع</th></tr></thead>
      <tbody><?php foreach ($month['days'] as $d => $parts): ?><tr><td><?= to_persian_digits((string)$d) ?> <?= e(JALALI_MONTHS[$jm]) ?></td><?php foreach ($used as $key => $_): ?><td class="num"><?= isset($parts[$key]) ? $fa($parts[$key]) : '—' ?></td><?php endforeach; ?><td class="num"><strong><?= $fa($dayTotals[$d]) ?></strong></td></tr><?php endforeach; ?></tbody>
    </table></div>
  </details>
</section>
<?php endif; ?>

<?= lazy_part_placeholder('history', 260, 'در حال بارگذاری ماه‌های قبل…', 'table') ?>

<?php else: ?>
<section class="card">
  <h2>گردش حساب <?= e($range['label']) ?></h2>
  <dl class="us-balance">
    <div><dt>موجودی ابتدای ماه</dt><dd class="num"><?= $fa($opening) ?></dd></div>
    <div class="is-in"><dt>اضافه شد</dt><dd class="num"><span dir="ltr">+<?= $fa($month['in']) ?></span></dd></div>
    <div class="is-out"><dt>کم شد</dt><dd class="num"><span dir="ltr">−<?= $fa($month['out']) ?></span></dd></div>
    <?php if ($held !== 0): ?><div><dt>رزرو ارسال‌های در جریان</dt><dd class="num"><span dir="ltr"><?= $held > 0 ? '+' : '−' ?><?= $fa(abs($held)) ?></span></dd></div><?php endif; ?>
    <div><dt><?= $isCurrent ? 'موجودی فعلی' : 'موجودی پایان ماه' ?></dt><dd class="num"><strong><?= $fa($closing) ?></strong></dd></div>
  </dl>
  <p class="hint">مبالغ به ریال است.<?php if ($held !== 0): ?> هر ارسال ابتدا هزینه‌ی احتمالی‌اش را رزرو می‌کند و بخش خرج‌نشده پس از پایان ارسال به موجودی برمی‌گردد.<?php endif; ?></p>
</section>

<section class="card">
  <div class="us-listhead">
    <nav class="us-tabs us-tabs-sm" aria-label="فیلتر تراکنش‌ها">
      <?php foreach (['' => 'همه', 'in' => 'اضافه‌شده‌ها', 'out' => 'کم‌شده‌ها'] as $dir => $label): ?>
        <a href="<?= e($link($jy, $jm, 'money', $dir !== '' ? ['direction' => $dir] : [])) ?>"<?= $direction === $dir ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <a class="btn btn-sm" href="/statement.php?<?= e(http_build_query(['y' => $jy, 'm' => $jm] + $who)) ?>">صورت‌حساب و PDF این ماه</a>
  </div>
  <?php if (!$rows): ?><p class="empty">در این ماه تراکنشی ثبت نشده است.</p><?php else: ?>
  <div class="table-wrap"><table class="us-moves">
    <thead><tr><th>تاریخ</th><th>بابت</th><th>شرح</th><th>مبلغ (ریال)</th><th>موجودی پس از آن</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $amount = (int)$r['amount']; $desc = financial_log_description($r, $names)
        . (isset($r['messages']) ? ' — ' . $fa($r['messages']) . ' ' . USAGE_GROUPED_SENDS[$r['reference_type']] : '');
        // A Latin reference (an API send's id) must not pull the text after it into its own direction.
        $desc = str_replace(' — ', "\u{200F} — ", $desc); ?>
      <tr>
        <td class="num"><?= e(jdate_from_utc((string)$r['created_at'])) ?></td>
        <td><?= e(financial_log_row_label($r)) ?></td>
        <td><?php if (($r['reference_type'] ?? '') === 'bulk_job' && $desc !== ''): ?><a href="/messages/bulk-jobs?id=<?= (int)$r['reference_id'] ?>"><?= e($desc) ?></a><?php else: ?><?= e($desc) ?: '—' ?><?php endif; ?></td>
        <td class="num"><strong class="<?= $amount >= 0 ? 'us-in' : 'us-out' ?>" dir="ltr"><?= $amount >= 0 ? '+' : '−' ?><?= $fa(abs($amount)) ?></strong></td>
        <td class="num"><?= $fa((int)$r['balance_after']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?= pager_links($page, pager_pages($count, $perPage), ['y' => $jy, 'm' => $jm, 'tab' => 'money'] + ($direction !== '' ? ['direction' => $direction] : []) + $who, 'page', $count) ?>
</section>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
