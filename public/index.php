<?php
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Onboarding.php';
if (!current_user()) {
    require __DIR__ . '/landing.php';
    exit;
}
$me = require_login();
$pageTitle = 'داشبورد';
$active = 'dashboard';

$onboarding = ($me['role'] !== 'admin' && onboarding_enabled()) ? onboarding_status($me) : null;

require_once __DIR__ . '/../app/Dashboard.php';
require_once __DIR__ . '/../app/views/panel-icons.php'; // the fragments' empty states run before header.php

// Everything below reads ELLSMS's own send records (bulk items + gateway send attempts); see
// app/Dashboard.php. The legacy backend's outbound_message is not used any more. Each section is a
// lazily loaded part (app/LazyParts.php): the page itself answers at once and the sections fill in.
$scopeUserIds = dashboard_scope_user_ids($me);
// Delivery figures (تحویل‌شده, نرخ تحویل, در انتظار گزارش) only for admins and customers on
// delivery-based billing (delivery_status_visible()); for anyone else «ناموفق» means a failed send.
$showDelivery = delivery_status_visible($me);

if (lazy_part_begin('today')) {
    $today      = dashboard_today_counts($scopeUserIds);
    $yesterday  = dashboard_yesterday_counts_so_far($scopeUserIds);
    $queued     = dashboard_queued_count($scopeUserIds);
    $pendingSch = (int)db()->query("SELECT COUNT(*) FROM ellsms_schedule WHERE status='active'" . ($me['role'] === 'admin' ? '' : ' AND user_id = ' . (int)$me['id']))->fetchColumn();
    $deliveryRate = dashboard_delivery_rate($today['delivered'], $today['sent']);
    // Against yesterday by this same time; for failures a rise is the bad direction.
    $delta = static function (int $now, int $before, bool $riseIsBad = false): string {
        $pct = dashboard_change_percent($now, $before);
        if ($pct === null) return '';
        $title = 'دیروز تا همین ساعت: ' . to_persian_digits(number_format($before));
        if ($pct === 0) return '<span class="stat-delta" title="' . e($title) . '">بدون تغییر نسبت به دیروز</span>';
        $good = ($pct > 0) !== $riseIsBad;
        return '<span class="stat-delta ' . ($good ? 'is-good' : 'is-bad') . '" title="' . e($title) . '">'
            . ($pct > 0 ? '↑' : '↓') . ' ' . to_persian_digits((string)abs($pct)) . '٪ <span class="stat-delta-note">نسبت به دیروز</span></span>';
    };
    // «کل پیامک‌های امروز» (the band, with the day's curve) and what became of them (the cards).
    // «ارسال‌شده» is everything the provider accepted — with delivery reports, minus what was reported
    // delivered (so a message reported undelivered stays here); «ناموفق» is what was refused at send
    // time. So ارسال‌شده + تحویل‌شده + ناموفق = کل (ارسال‌شده + ناموفق without delivery reports).
    // «در صف ارسال» is not tried yet, so not in کل.
    $sentKey = $showDelivery ? 'not_delivered' : 'sent';
    $fa = static fn(int $n): string => to_persian_digits(number_format($n));
    $hours = dashboard_hourly_counts($scopeUserIds);
    $hourMax = max(1, ...$hours['today'], ...$hours['yesterday']);
    $peak = array_search(max($hours['today']), $hours['today'], true);
    $peakText = $hours['today'][$peak] > 0
        ? 'شلوغ‌ترین ساعت: ' . to_persian_digits($peak . ' تا ' . ($peak + 1)) . ' با ' . $fa($hours['today'][$peak]) . ' پیام'
        : 'امروز هنوز پیامکی ارسال نشده است';
    $todayPath = dashboard_line_path($hours['today'], $hourMax, 24, 960, 140);
    $lastX = round(960 - (count($hours['today']) - 0.5) * 40, 1);
    $cards = [
        ['sent', 'is-sent', 'ارسال‌شده امروز', 'send', $sentKey, $showDelivery ? '' : $delta($today['sent'], $yesterday['sent'])],
        $showDelivery ? ['delivered', 'is-ok', 'تحویل‌شده امروز', 'check', 'delivered', $delta($today['delivered'], $yesterday['delivered'])] : null,
        ['failed', 'is-bad', 'ناموفق امروز', 'ban', 'send_failed', $delta($today['send_failed'], $yesterday['send_failed'], true)],
    ];
    ?>
<section class="dash-hero" aria-label="پیامک‌های امروز">
  <div class="dash-hero-main">
    <div class="stat-label">کل پیامک‌های امروز</div>
    <div class="stat-value"><span class="stat-unit">پارت</span> <?= $fa($today['total_parts']) ?></div>
    <div class="stat-foot"><span class="stat-parts"><?= $fa($today['total']) ?> پیام</span><?= $delta($today['total'], $yesterday['total']) ?></div>
  </div>
  <div class="dash-hours" role="img" aria-label="پیام‌های امروز به تفکیک ساعت؛ <?= e($peakText) ?>">
    <div class="dash-hours-head"><span><?= e($peakText) ?></span><span class="dash-hours-key"><span><i></i>امروز</span><span class="is-before"><i></i>دیروز</span></span></div>
    <div class="dash-hours-plot">
      <svg viewBox="0 0 960 140" preserveAspectRatio="none" aria-hidden="true">
        <defs><linearGradient id="dashHours" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#7ff0dc" stop-opacity=".34"/><stop offset="1" stop-color="#7ff0dc" stop-opacity="0"/></linearGradient></defs>
        <path class="dash-hours-base" d="M0 140H960"/>
        <path class="dash-hours-before" d="<?= dashboard_line_path($hours['yesterday'], $hourMax, 24, 960, 140) ?>"/>
        <path class="dash-hours-area" d="<?= $todayPath ?>L<?= $lastX ?> 140L940 140Z"/>
        <path class="dash-hours-now" pathLength="1" d="<?= $todayPath ?>"/>
      </svg>
      <ol class="dash-hours-cols" aria-hidden="true">
        <?php for ($h = 0; $h < 24; $h++): ?><li><div class="dash-tip"><strong>ساعت <?= to_persian_digits($h . ' تا ' . ($h + 1)) ?></strong><?php if (isset($hours['today'][$h])): ?><span class="dash-tip-row"><span>امروز</span><b><?= $fa($hours['today'][$h]) ?></b></span><?php endif; ?><span class="dash-tip-row"><span>دیروز</span><b><?= $fa($hours['yesterday'][$h]) ?></b></span></div></li><?php endfor; ?>
      </ol>
    </div>
    <div class="dash-hours-x" aria-hidden="true"><?php foreach ([0, 6, 12, 18, 24] as $h): ?><span><?= to_persian_digits((string)$h) ?></span><?php endforeach; ?></div>
  </div>
</section>
<div class="grid dash-stats<?= $showDelivery ? ' has-4' : '' ?>">
  <?php foreach (array_filter($cards) as [$key, $tone, $label, $icon, $field, $change]): ?>
  <div class="stat <?= $tone ?>"<?= $key === 'sent' && $showDelivery ? ' title="اپراتور پذیرفته و گزارش «تحویل‌شده» برای آن نرسیده است"' : '' ?>>
    <div class="stat-head"><span class="stat-icon"><?= panel_icon($icon) ?></span><div class="stat-label"><?= $label ?></div></div>
    <div class="stat-value"><span class="stat-unit">پارت</span> <?= $fa($today[$field . '_parts']) ?></div>
    <div class="stat-foot">
      <span class="stat-rate stat-parts"><?= $fa($today[$field]) ?> پیام</span>
      <?php if ($key === 'delivered' && $deliveryRate !== null): ?><span class="stat-rate">نرخ تحویل <strong><?= to_persian_digits((string)$deliveryRate) ?>٪</strong></span><?php endif; ?>
      <?= $change ?>
    </div>
    <div class="stat-share" title="<?= to_persian_digits((string)round($today[$field] / max(1, $today['total']) * 100)) ?>٪ از پیام‌های امروز"><span style="width:<?= round($today[$field] / max(1, $today['total']) * 100, 1) ?>%"></span></div>
  </div>
  <?php endforeach; ?>
  <div class="stat is-queue">
    <div class="stat-head"><span class="stat-icon"><?= panel_icon('clock') ?></span><div class="stat-label">در صف ارسال</div></div>
    <div class="stat-value"><?= $fa($queued) ?></div>
    <div class="stat-foot"><span class="stat-rate"><?= $pendingSch > 0 ? to_persian_digits((string)$pendingSch) . ' زمان‌بندی فعال' : 'زمان‌بندی فعالی نیست' ?></span></div>
  </div>
</div>

<?php
    exit;
}

if (lazy_part_begin('chart')) {
    $range = dashboard_chart_days($_GET['days'] ?? '');
    $days = dashboard_daily_breakdown($scopeUserIds, $range);
    if (!$showDelivery) {
        // Without delivery states a bar is what the provider took (ارسال‌شده) and what it refused.
        $days = array_map(static fn(array $d): array => ['sent' => $d['sent'], 'delivered' => $d['sent'], 'pending' => 0, 'failed' => $d['send_failed']], $days);
    }
    $scale = dashboard_chart_scale(max(array_map(static fn(array $d): int => $d['delivered'] + $d['pending'] + $d['failed'], $days)));
    $weekdayShort = ['شنبه'=>'ش','یک‌شنبه'=>'ی','دوشنبه'=>'د','سه‌شنبه'=>'س','چهارشنبه'=>'چ','پنج‌شنبه'=>'پ','جمعه'=>'ج'];
    $todayKey = array_key_last($days);
    $percent = static fn(int $v): string => rtrim(rtrim(number_format($v / $scale['top'] * 100, 2, '.', ''), '0'), '.') . '%';
    $fa = static fn(int $n): string => to_persian_digits(number_format($n));
    $parts = $showDelivery
        ? ['delivered' => 'تحویل‌شده', 'pending' => 'در انتظار گزارش', 'failed' => 'ناموفق']
        : ['delivered' => 'ارسال‌شده', 'failed' => 'ناموفق'];
    $sums = array_map(static fn(string $key): int => array_sum(array_column($days, $key)), array_combine(array_keys($parts), array_keys($parts)));
    $sumAll = array_sum($sums);
    $share = static fn(int $v): float => $sumAll > 0 ? round($v / $sumAll * 100, 2) : 0.0;
    ?>
<div class="dash-insight" id="dashInsight" data-dash-insight>
<div class="card dash-chart-card">
  <div class="dash-chart-head">
    <h2>پیامک‌های <?= to_persian_digits((string)$range) ?> روز اخیر</h2>
    <nav class="dash-range" aria-label="بازه‌ی نمودار">
      <?php foreach ([7, 30] as $n): ?><a href="/index.php?days=<?= $n ?>#dashInsight" data-dash-days="<?= $n ?>"<?= $n === $range ? ' aria-current="true"' : '' ?>><?= to_persian_digits((string)$n) ?> روز</a><?php endforeach; ?>
    </nav>
  </div>
  <div class="dash-chart">
    <div class="dash-grid" aria-hidden="true">
      <?php foreach ($scale['ticks'] as $tick): ?>
        <div class="dash-gridline" style="--y:<?= $percent($tick) ?>"><span><?= $fa($tick) ?></span></div>
      <?php endforeach; ?>
    </div>
    <ol class="dash-bars<?= $range > 7 ? ' is-dense' : '' ?>">
      <?php $i = 0; foreach ($days as $d => $c):
          $i++;
          $wd = (int)date('w', strtotime($d)); // 0=Sun..6=Sat (PHP)
          $faWeekday = JALALI_WEEKDAYS[($wd + 1) % 7];
          $dayLabel = $faWeekday . ' ' . jdate_long($d) . ($d === $todayKey ? ' (امروز)' : '');
          $summary = $dayLabel . ($showDelivery ? '؛ ارسال‌شده ' . $fa($c['sent']) : '');
          foreach ($parts as $key => $label) $summary .= ($showDelivery ? '، ' : '؛ ') . $label . ' ' . $fa($c[$key]);
          // Over a month only every fifth day is named, by its day of the month, counting back from today.
          $tickLabel = $range === 7 ? ($weekdayShort[$faWeekday] ?? '') : (($range - $i) % 5 === 0 ? to_persian_digits((string)gregorian_to_jalali(...array_map('intval', explode('-', $d)))[2]) : '');
      ?>
        <li class="dash-bar<?= $d === $todayKey ? ' is-today' : '' ?>" tabindex="0" aria-label="<?= e($summary) ?>">
          <div class="dash-bar-track">
            <div class="dash-bar-stack">
              <?php foreach ($parts as $key => $_): if ($c[$key] > 0): ?><span class="dash-seg is-<?= $key ?>" style="--v:<?= $percent($c[$key]) ?>"></span><?php endif; endforeach; ?>
            </div>
            <div class="dash-tip" aria-hidden="true">
              <strong><?= e($dayLabel) ?></strong>
              <?php if ($showDelivery): ?><span class="dash-tip-row"><span>ارسال‌شده</span><b><?= $fa($c['sent']) ?></b></span><?php endif; ?>
              <?php foreach ($parts as $key => $label): ?>
                <span class="dash-tip-row"><span><span class="dash-swatch is-<?= $key ?>"></span><?= $label ?></span><b><?= $fa($c[$key]) ?></b></span>
              <?php endforeach; ?>
            </div>
          </div>
          <span class="dash-bar-x" aria-hidden="true"><?= e($tickLabel) ?></span>
        </li>
      <?php endforeach; ?>
    </ol>
  </div>
</div>
<div class="card dash-ring-card">
  <h2>سرنوشت پیام‌ها</h2>
  <div class="dash-ring">
    <svg viewBox="0 0 120 120" aria-hidden="true">
      <circle cx="60" cy="60" r="52"/>
      <?php $at = 0.0; foreach ($sums as $key => $n): if ($n > 0): ?><circle class="is-<?= $key ?>" cx="60" cy="60" r="52" pathLength="100" stroke-dasharray="<?= $share($n) ?> 100" stroke-dashoffset="<?= -$at ?>"/><?php $at += $share($n); endif; endforeach; ?>
    </svg>
    <div class="dash-ring-text"><strong><?= $sumAll > 0 ? to_persian_digits((string)round($share($sums['delivered']))) . '٪' : '—' ?></strong><?= $parts['delivered'] ?></div>
  </div>
  <ul class="dash-ring-list">
    <?php foreach ($parts as $key => $label): ?><li><span class="dash-swatch is-<?= $key ?>" aria-hidden="true"></span><?= $label ?><b><?= $fa($sums[$key]) ?></b></li><?php endforeach; ?>
  </ul>
</div>
</div>

<?php
    exit;
}

if (lazy_part_begin('recent')) {
    $recent = dashboard_recent_messages($scopeUserIds, 10);
    $usernames = is_admin() ? system_account_names(backend_usernames_by_ids(array_column($recent, 'user_id'))) : [];
    $systemFor = is_admin() ? system_message_users(array_filter($recent, static fn(array $m): bool => $m['source'] === 'direct')) : [];
    ?>
<?= lazy_part_tab_count('recent', '(' . to_persian_digits((string)count($recent)) . ')') ?>
<div class="card">
  <h2>آخرین پیامک‌ها <a class="btn btn-sm btn-ghost" style="float:left" href="/reports.php">مشاهده‌ی گزارش کامل ←</a></h2>
  <div class="table-wrap">
  <table data-cards class="dash-recent<?= is_admin() ? ' has-user' : '' ?>">
    <caption class="sr-only">آخرین پیامک‌های ارسال‌شده</caption>
    <thead>
      <tr><?php if (is_admin()): ?><th scope="col">کاربر</th><?php endif; ?><th scope="col">گیرنده</th><th scope="col">متن پیام</th><th scope="col">نوع ارسال</th><th scope="col">وضعیت</th><th scope="col">زمان</th></tr>
    </thead>
    <tbody>
    <?php foreach ($recent as $m): ?>
      <tr>
        <?php if (is_admin()): ?><td><?= e($usernames[$m['user_id']] ?? ('#' . $m['user_id'])) ?><?php if ($m['source'] === 'direct' && !empty($systemFor[(int)$m['id']])): ?><br><small class="muted"><?= e(system_message_users_text($systemFor[(int)$m['id']])) ?></small><?php endif; ?></td><?php endif; ?>
        <td class="msisdn"><?= e($m['destination'] !== '' ? $m['destination'] : '—') ?></td>
        <td class="msg-preview" title="<?= e($m['content']) ?>"><?= e($m['content'] !== '' ? mb_strimwidth($m['content'], 0, 60, '…') : '—') ?></td>
        <td><?php if ($m['source'] === 'bulk'): ?><a href="/messages/bulk-jobs?id=<?= (int)$m['job_id'] ?>"><?= e($m['job_title'] ?: ('ارسال #' . $m['job_id'])) ?></a><?php else: ?><?= e(report_reference_type_label($m['reference_type'])) ?><?php endif; ?></td>
        <?php $mStatus = $showDelivery ? $m['status'] : report_canonical_status(null, $m['send_status']); ?>
        <td><span class="badge badge-<?= e($mStatus['class']) ?>"><?= e($mStatus['label']) ?></span></td>
        <td class="num"><?= jdate_from_utc($m['at']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$recent): ?><tr><td colspan="<?= is_admin() ? 6 : 5 ?>" class="empty-cell"><?= panel_empty_state('هنوز پیامکی ارسال نشده', 'اولین پیامک را بفرستید تا وضعیتش اینجا نمایش داده شود.', ['/send.php', 'ارسال پیامک'], 'send') ?></td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
<?php
    exit;
}

if (lazy_part_begin('jobs')) {
    $jobs = dashboard_recent_jobs($scopeUserIds, 5);
    $usernames = is_admin() ? backend_usernames_by_ids(array_column($jobs, 'user_id')) : [];
    // A bulk job is sending: the page refreshes its numbers every 30 seconds while the tab is visible.
    $hasRunning = (bool)array_filter($jobs, static fn(array $j): bool => $j['status'] === 'processing');
    ?>
<?= lazy_part_tab_count('bulk', '(' . to_persian_digits((string)count($jobs)) . ')') ?>
<?= $hasRunning ? lazy_part_refresh_marker(30) : '' ?>
<div class="card">
  <h2>ارسال‌های حجیم اخیر <a class="btn btn-sm btn-ghost" style="float:left" href="/reports-bulk.php">همه‌ی ارسال‌های حجیم ←</a></h2>
  <?php if (!$jobs): ?><?= panel_empty_state('هنوز ارسال حجیمی ثبت نشده', 'برای ارسال به تعداد زیادی شماره، فایل اکسل یا گروهی از مخاطبین را در صفحه‌ی ارسال انتخاب کنید.', ['/send.php', 'شروع ارسال'], 'users') ?><?php endif; ?>
  <div class="dash-jobs">
    <?php foreach ($jobs as $j):
      $total = max(1, (int)$j['total_rows']);
      $sent = (int)$j['sent_rows']; $failed = (int)$j['failed_rows'];
      $remaining = max(0, (int)$j['total_rows'] - $sent - $failed);
      $jobStatus = match ($j['status']) { 'processing' => ['در حال ارسال', 'processing'], 'pending' => ['در انتظار', 'pending'], 'done' => ['تمام‌شده', 'done'], 'cancelled' => ['لغو شده', 'cancelled'], default => [$j['status'], 'unknown'] };
    ?>
      <a class="dash-job" href="/messages/bulk-jobs?id=<?= (int)$j['id'] ?>">
        <div class="dash-job-head">
          <span class="dash-job-title"><?= e($j['title'] ?: ('ارسال #' . $j['id'])) ?><?php if (is_admin()): ?> <span class="hint">· <?= e($usernames[(int)$j['user_id']] ?? ('#' . $j['user_id'])) ?></span><?php endif; ?></span>
          <span class="badge badge-<?= e($jobStatus[1]) ?>"><?= e($jobStatus[0]) ?></span>
        </div>
        <div class="dash-progress" title="<?= to_persian_digits((string)round(($sent + $failed) / $total * 100)) ?>٪">
          <span class="dash-progress-ok" style="width:<?= round($sent / $total * 100, 2) ?>%"></span><span class="dash-progress-bad" style="width:<?= round($failed / $total * 100, 2) ?>%"></span>
        </div>
        <div class="dash-job-meta hint">
          ارسال‌شده <span class="num"><?= to_persian_digits(number_format($sent)) ?></span>
          · ناموفق <span class="num"><?= to_persian_digits(number_format($failed)) ?></span>
          · باقی‌مانده <span class="num"><?= to_persian_digits(number_format($remaining)) ?></span>
          از <span class="num"><?= to_persian_digits(number_format((int)$j['total_rows'])) ?></span>
        </div>
      </a>
    <?php endforeach; ?>
  </div>
</div>
<?php
    exit;
}

// News from the reseller(s) above this account (app/ResellerPanel.php).
$resellerAnnouncements = $me['role'] !== 'admin' ? reseller_announcements_for_customer((int)$me['id']) : [];
require __DIR__ . '/../app/views/header.php';
// Shortcuts to the everyday jobs, each only when its menu is open for this account ($nav: header.php).
$quickActions = array_filter([
    isset($nav['new_send'])   ? ['/new-send.php', 'ارسال سریع', 'یک متن برای چند شماره', 'send', true] : null,
    isset($nav['contacts'])   ? ['/contacts.php#add', 'افزودن مخاطب', 'ذخیره در دفترچه', 'users', false] : null,
    isset($nav['buy_credit']) ? ['/buy-credit.php', 'خرید اعتبار', 'شارژ کیف پول', 'wallet', false] : null,
    isset($nav['reports'])    ? ['/reports.php', 'گزارش ارسال', 'وضعیت هر پیام', 'chart', false] : null,
]);
?>
<?php if ($quickActions): ?>
<nav class="dash-actions" aria-label="میانبرها">
  <?php foreach ($quickActions as [$href, $label, $hint, $icon, $primary]): ?>
    <a class="dash-action<?= $primary ? ' is-primary' : '' ?>" href="<?= $href ?>"><span class="dash-action-icon"><?= panel_icon($icon) ?></span><span><strong><?= $label ?></strong><small><?= $hint ?></small></span></a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
<?php if ($resellerAnnouncements): ?>
<div class="card reseller-news">
  <h2>اطلاعیه‌های نماینده</h2>
  <?php foreach ($resellerAnnouncements as $news): ?>
    <div class="flash flash-<?= e($news['severity'] === 'error' ? 'error' : ($news['severity'] === 'success' ? 'success' : 'info')) ?>">
      <strong><?= e($news['title']) ?></strong> <span class="hint"><?= e(jdate_from_utc((string)$news['created_at'])) ?></span>
      <div style="margin-top:6px"><?= nl2br(e($news['body'])) ?></div>
    </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($onboarding && !$onboarding['complete']): ?>
<div class="card dash-welcome">
  <div>
    <div class="hint">شروع کار با داتیس رایان گستر ایرانیان</div>
    <h2>تکمیل حساب: <?= to_persian_digits((string)$onboarding['progress']) ?>٪</h2>
    <div class="stat-share"><span style="width:<?= (int)$onboarding['progress'] ?>%"></span></div>
    <p class="hint" style="margin:10px 0 0">مشخصات، احراز هویت، اعتبار و اولین ارسال را مرحله‌به‌مرحله کامل کنید.</p>
  </div>
  <a class="btn btn-primary" href="/onboarding.php">ادامه راه‌اندازی حساب</a>
</div>
<?php endif; ?>

<?= lazy_part_placeholder('today', 400, shape: 'hero') ?>
<?= lazy_part_placeholder('chart', 370, shape: 'chart') ?>

<?php
/*
 * The two lists share one place below the chart (same tabs as the reports page, assets/js/forms.js);
 * today's numbers and the chart stay visible. The open tab is remembered for the browser session, so
 * the 30-second refresh while a bulk job is sending keeps it.
 */
?>
<div class="tabs" data-tabs="dashboard" style="margin-top:22px">
<nav class="tabs-nav" role="tablist" aria-label="فعالیت‌های اخیر">
  <button type="button" role="tab" data-tab="recent">آخرین پیامک‌ها<span class="tab-count"></span></button>
  <button type="button" role="tab" data-tab="bulk">ارسال‌های حجیم اخیر<span class="tab-count"></span></button>
</nav>

<section class="tab-panel" data-panel="recent" role="tabpanel">
<?= lazy_part_placeholder('recent', 260, shape: 'table') ?>
</section>

<section class="tab-panel" data-panel="bulk" role="tabpanel">
<?= lazy_part_placeholder('jobs', 260, shape: 'list') ?>
</section>
</div>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
