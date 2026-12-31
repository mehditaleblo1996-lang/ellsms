<?php
/**
 * «گزارش شماره‌های فرستنده»: what every sender line — or every customer and each of its lines — sent in
 * the picked days: messages, SMS parts, per mobile operator, per outgoing gateway and per status, with a
 * per-day part. Data, caching and the definitions live in app/Reports/SenderReport.php.
 *
 *   view=senders (default)  a row per line; a line opened (sender=) shows who used it and its days
 *   view=users              a row per customer; a customer opened (user_id=) shows each of its lines (admins)
 * A customer sees its own organization's lines only, without gateways, and the received count only on
 * delivery-based billing (delivery_status_visible()) — the same rules as «گزارش اپراتورها».
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Reports/SenderReport.php';
require_once __DIR__ . '/../app/views/panel-icons.php'; // lazily loaded parts run before header.php
$me = require_login();
if (!is_admin()) require_permission(Permissions::REPORTS_VIEW);

$admin = is_admin();
$showDelivery = delivery_status_visible($me);
$hideRemoved = hidden_messages_apply_to_viewer();
$pageTitle = 'گزارش شماره‌های فرستنده';
$active = 'sender_report';

$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
$daysAgo = static fn(int $n): string => (new DateTimeImmutable($today))->modify("-{$n} day")->format('Y-m-d');
[$from, $to] = sender_report_range(jalali_request_to_gregorian('from') ?? $daysAgo(29), jalali_request_to_gregorian('to') ?? $today, $today);

$view = $admin && ($_GET['view'] ?? '') === 'users' ? 'users' : 'senders';
$userFilter = $admin ? report_user_filter($_GET['user_id'] ?? 0) : 0;
$userId = $userFilter !== 0 ? report_user_filter_id($userFilter) : null;
$gatewayRaw = $_GET['gateway_id'] ?? '';
$gatewayId = $admin && is_string($gatewayRaw) && ctype_digit($gatewayRaw) ? (int)$gatewayRaw : null; // 0 = no recorded gateway
$vip = $admin ? vip_filter_from($_GET) : '';
$typed = sender_report_sender_input(is_string($_GET['sender'] ?? null) ? $_GET['sender'] : '');
$scope = operator_report_scope($me, $admin, 0);

/** This page's address with the current filters, $over replacing some of them (null drops one). */
$link = static function (array $over = [], bool $dates = true) use ($view, $userId, $gatewayId, $vip, $typed, $from, $to): string {
    $q = array_filter(array_replace([
        'view' => $view === 'users' ? 'users' : null,
        'user_id' => $userId !== null ? report_user_param($userId) : null,
        'gateway_id' => $gatewayId,
        'vip' => $vip !== '' ? $vip : null,
        'sender' => $typed !== '' ? $typed : null,
    ], $over), static fn($v): bool => $v !== null);
    return '/sender-report.php?' . http_build_query($q + ($dates ? customer_counts_date_query($from, $to) : []));
};

/** The dataset, narrowed to the filters: rows, the matched lines (null = no line filter) and the names. */
$load = static function () use ($scope, $admin, $hideRemoved, $from, $to, $userId, $gatewayId, $typed, $vip): array {
    $data = sender_report_dataset($scope, $admin, $hideRemoved, $from, $to);
    $senders = $typed === '' ? null : sender_report_match(array_values(array_unique(array_map('strval', array_column($data['rows'], 1)))), $typed);
    $data['senders'] = $senders;
    $data['rows'] = sender_report_filter($data['rows'], ['user_id' => $userId, 'gateway_id' => $gatewayId, 'senders' => $senders, 'vip' => $vip], $vip !== '' ? vip_user_ids() : []);
    return $data;
};
// What a row of the main table is: a line, or a customer. An opened line lists its customers and an
// opened customer its lines.
$rowKind = static fn(?array $senders): string => $admin && ($view === 'users' ? $userId === null : ($senders !== null && count($senders) === 1 && $userId === null)) ? 'user' : 'sender';
$userName = static function (array $data, int $uid): array {
    $u = $data['users'][$uid] ?? [];
    $username = (string)($u['username'] ?? '');
    $name = (string)($u['name'] ?? '');
    return ['name' => $name !== '' ? $name : ($username !== '' ? $username : '#' . $uid), 'username' => $username, 'company' => (string)($u['company'] ?? '')];
};

if (isset($_GET['export'])) {
    $data = $load();
    $kind = $rowKind($data['senders']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sender-report-' . $from . '_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF");
    $head = $kind === 'user' ? ['شناسه کاربر', 'نام کاربری', 'نام', 'نام شرکت', 'تعداد شماره'] : ['شماره فرستنده'];
    array_push($head, 'کل ارسال (پیام)', 'کل ارسال (پارت)');
    foreach (SENDER_REPORT_OPERATORS as $label) array_push($head, $label . ' (پیام)', $label . ' (پارت)');
    if ($admin) foreach (SENDER_REPORT_STATUS_LABELS as $label) array_push($head, $label . ' (پیام)', $label . ' (پارت)');
    elseif ($showDelivery) array_push($head, 'تحویل گرفته‌شده (پیام)', 'تحویل گرفته‌شده (پارت)');
    fputcsv($out, $head);
    $values = static function (array $b) use ($admin, $showDelivery): array {
        $v = [$b['n'], $b['p']];
        foreach (array_keys(SENDER_REPORT_OPERATORS) as $op) array_push($v, ...($b['ops'][$op] ?? [0, 0]));
        if ($admin) foreach (array_keys(SENDER_REPORT_STATUS_LABELS) as $st) array_push($v, ...($b['status'][$st] ?? [0, 0]));
        elseif ($showDelivery) foreach ([0, 1] as $i) $v[] = $b['groups']['delivered'][$i] + ($b['status']['sent'][$i] ?? 0);
        return $v;
    };
    foreach (sender_report_fold($data['rows'], $kind === 'user' ? 0 : 1) as $key => $b) {
        if (!$admin && $b['n'] === 0) continue;
        $u = $kind === 'user' ? $userName($data, (int)$key) : null;
        fputcsv($out, csv_safe_row([...($u !== null ? [(int)$key, $u['username'], $u['name'], $u['company'], count($b['senders'])]
            : [(string)$key !== '' ? (string)$key : SENDER_REPORT_NO_SENDER]), ...$values($b)]));
    }
    fputcsv($out, [...($kind === 'user' ? ['', '', 'جمع کل', '', ''] : ['جمع کل']), ...$values(sender_report_total($data['rows']))]);
    exit;
}

/** Count over parts, for one table cell. */
$cell = static fn(int $n, int $p, string $class = ''): string => '<td class="num snd-num' . ($n === 0 ? ' is-zero' : '') . ($class !== '' ? ' ' . $class : '') . '" data-v="' . $n . '">'
    . operator_report_num($n) . '<small>' . operator_report_num($p) . ' پارت</small></td>';
/** The operator, status columns shared by the main table and the per-day one. */
$measures = static function (array $b) use ($cell, $admin, $showDelivery): string {
    $html = $cell($b['n'], $b['p'], 'snd-total');
    foreach (array_keys(SENDER_REPORT_OPERATORS) as $op) $html .= $cell(...[...($b['ops'][$op] ?? [0, 0])]);
    if ($admin) {
        foreach (['delivered', 'waiting', 'failed', 'queued'] as $g) $html .= $cell($b['groups'][$g][0], $b['groups'][$g][1], 'is-' . $g);
        $rate = operator_report_percent($b['groups']['delivered'][0], $b['n']);
        $html .= '<td class="snd-rate" data-v="' . $rate . '">' . ($b['n'] > 0 ? '<span class="num">' . sender_report_percent($b['groups']['delivered'][0], $b['n']) . '</span>' . sender_report_status_bar($b) : '—') . '</td>';
    } elseif ($showDelivery) {
        $html .= $cell($b['groups']['delivered'][0] + ($b['status']['sent'][0] ?? 0), $b['groups']['delivered'][1] + ($b['status']['sent'][1] ?? 0), 'is-delivered');
    }
    return $html;
};
$measureHeads = static function () use ($admin, $showDelivery): string {
    $html = '<th data-sort="num" aria-sort="none">کل ارسال</th>';
    foreach (SENDER_REPORT_OPERATORS as $op => $label) $html .= '<th data-sort="num" aria-sort="none"><span class="snd-th-op">' . sender_report_operator_mark($op, 18) . e($label) . '</span></th>';
    if ($admin) {
        foreach (['delivered', 'waiting', 'failed', 'queued'] as $g) $html .= '<th data-sort="num" aria-sort="none">' . e(SENDER_REPORT_GROUPS[$g][0]) . '</th>';
        $html .= '<th data-sort="num" aria-sort="none">نرخ تحویل</th>';
    } elseif ($showDelivery) {
        $html .= '<th data-sort="num" aria-sort="none">تحویل گرفته‌شده</th>';
    }
    return $html;
};

if (lazy_part_begin('report')) {
    $data = $load();
    $rows = $data['rows'];
    $total = sender_report_total($rows);
    $byOperator = sender_report_fold($rows, 2);
    $byName = sender_report_fold(array_values(array_filter($rows, static fn(array $r): bool => $r[2] === 'other')), 3);
    $byGateway = $admin ? sender_report_fold($rows, 4) : [];
    $kind = $rowKind($data['senders']);
    $list = sender_report_fold($rows, $kind === 'user' ? 0 : 1);
    if (!$admin) $list = array_filter($list, static fn(array $b): bool => $b['n'] > 0);

    // The second column: a customer's line count, or a line's customers — not when one customer is open.
    $withOther = $admin && ($kind === 'user' || $userId === null);

    // What is open: a customer and / or a line, with the way back.
    $openSender = $data['senders'] !== null && count($data['senders']) === 1 ? $data['senders'][0] : null;
    $openUser = $userId !== null ? $userName($data, $userId) : null;
    if ($openUser !== null || $openSender !== null || $gatewayId !== null): ?>
<div class="snd-open">
  <?php if ($openUser !== null): ?><span class="snd-open-item"><?= panel_icon('user') ?><b><?= e($openUser['name']) ?></b><?php if ($openUser['company'] !== ''): ?><small><?= e($openUser['company']) ?></small><?php endif; ?>
    <a href="<?= e($link(['user_id' => null])) ?>" aria-label="برداشتن کاربر"><?= panel_icon('close') ?></a></span><?php endif; ?>
  <?php if ($openSender !== null): ?><span class="snd-open-item"><?= panel_icon('phone') ?><b><bdi><?= e($openSender) ?></bdi></b>
    <a href="<?= e($link(['sender' => null])) ?>" aria-label="برداشتن شماره"><?= panel_icon('close') ?></a></span><?php endif; ?>
  <?php if ($gatewayId !== null): ?><span class="snd-open-item"><?= panel_icon('link') ?><b><?= e($gatewayId === 0 ? SENDER_REPORT_NO_GATEWAY : ($data['gateways'][$gatewayId]['name'] ?? '#' . $gatewayId)) ?></b>
    <a href="<?= e($link(['gateway_id' => null])) ?>" aria-label="برداشتن درگاه"><?= panel_icon('close') ?></a></span><?php endif; ?>
</div>
    <?php endif;

    if ($data['pending'] > 0): ?>
<p class="snd-pending">آمار <?= to_persian_digits((string)$data['pending']) ?> روز از این بازه هنوز آماده نشده و در اعداد زیر نیست. این روزها در پس‌زمینه آماده می‌شوند؛ چند دقیقه‌ی دیگر دوباره ببینید.</p>
    <?php endif;
    if ($data['parts_incomplete']): ?>
<p class="hint">برای بعضی روزهای این بازه تعداد پارت در دسترس نیست (پیام‌های آن روزها پیش از ثبت تعداد پارت بایگانی شده‌اند). تعداد پیام‌ها کامل است.</p>
    <?php endif; ?>

<div class="report-stats snd-stats">
  <div class="stat stat-accent"><div class="stat-label">کل ارسال</div><div class="stat-value"><span class="stat-unit">پارت</span> <?= operator_report_num($total['p']) ?></div><div class="stat-meta"><?= operator_report_num($total['n']) ?> پیام</div></div>
  <?php if ($admin): foreach (['delivered', 'waiting', 'failed', 'queued'] as $g): [$n, $p] = $total['groups'][$g]; ?>
  <div class="stat"><div class="stat-label"><i class="snd-dot is-<?= $g ?>"></i><?= e(SENDER_REPORT_GROUPS[$g][0]) ?></div><div class="stat-value"><span class="stat-unit">پارت</span> <?= operator_report_num($p) ?></div>
    <div class="stat-meta"><?= operator_report_num($n) ?> پیام<?php if ($g !== 'queued'): ?> · <?= sender_report_percent($n, $total['n']) ?><?php endif; ?></div></div>
  <?php endforeach; elseif ($showDelivery): $n = $total['groups']['delivered'][0] + ($total['status']['sent'][0] ?? 0); $p = $total['groups']['delivered'][1] + ($total['status']['sent'][1] ?? 0); ?>
  <div class="stat"><div class="stat-label">تحویل گرفته‌شده</div><div class="stat-value"><span class="stat-unit">پارت</span> <?= operator_report_num($p) ?></div><div class="stat-meta"><?= operator_report_num($n) ?> پیام · <?= sender_report_percent($n, $total['n']) ?></div></div>
  <?php endif; ?>
  <div class="stat"><div class="stat-label">شماره‌های فرستنده</div><div class="stat-value"><?= operator_report_num(count($admin ? $total['senders'] : array_filter(sender_report_fold($rows, 1), static fn(array $b): bool => $b['n'] > 0))) ?></div><div class="stat-meta"><?= $admin ? operator_report_num(count($total['users'])) . ' کاربر' : 'در این بازه ارسال داشته‌اند' ?></div></div>
</div>

<section class="snd-section" aria-labelledby="sndOps">
  <h2 id="sndOps">اپراتور گیرنده</h2>
  <div class="snd-cards">
  <?php foreach (SENDER_REPORT_OPERATORS as $op => $label): $b = $byOperator[$op] ?? sender_report_bucket(); ?>
    <article class="snd-card snd-op-card snd-op-<?= $op ?>">
      <header><?= sender_report_operator_mark($op, 30) ?><h3><?= e($label) ?></h3><b class="snd-share"><?= sender_report_percent($b['n'], $total['n']) ?></b></header>
      <p class="snd-figure"><strong><?= operator_report_num($b['n']) ?></strong> پیام <span><?= operator_report_num($b['p']) ?> پارت</span></p>
      <span class="snd-sharebar"><i style="width:<?= operator_report_percent($b['n'], $total['n']) ?>%"></i></span>
      <?php if ($op === 'other' && $byName !== []): ?><p class="snd-names"><?= e(implode('، ', array_map(static fn($k): string => $k . ' ' . operator_report_num($byName[$k]['n']), array_slice(array_keys($byName), 0, 4)))) ?></p><?php endif; ?>
      <?php if ($admin): ?><dl class="snd-statuses">
        <?php foreach (SENDER_REPORT_STATUS_LABELS as $st => $stLabel): if (empty($b['status'][$st][0])) continue; ?>
        <div><dt><i class="snd-dot is-<?= sender_report_group($st) ?>"></i><?= e($stLabel) ?></dt><dd><?= operator_report_num($b['status'][$st][0]) ?></dd></div>
        <?php endforeach; ?>
      </dl><?php endif; ?>
    </article>
  <?php endforeach; ?>
  </div>
</section>

<?php if ($admin && $byGateway): ?>
<section class="snd-section" aria-labelledby="sndGws">
  <h2 id="sndGws">درگاه خروجی</h2>
  <div class="snd-cards">
  <?php foreach ($byGateway as $gid => $b): $gid = (int)$gid; $g = $data['gateways'][$gid] ?? null; ?>
    <article class="snd-card snd-gw-card">
      <header><?= sender_report_gateway_mark($gid, $g) ?>
        <h3><a href="<?= e($link(['gateway_id' => $gid])) ?>"><?= e($gid === 0 ? SENDER_REPORT_NO_GATEWAY : ($g['name'] ?? '#' . $gid)) ?></a>
          <?php if ($g !== null): ?><small><?= $g['protocol'] === 'smpp' ? 'SMPP' : 'وب‌سرویس' ?><?= $g['archived'] ? ' · بایگانی‌شده' : '' ?></small><?php endif; ?></h3>
        <b class="snd-share"><?= sender_report_percent($b['n'], $total['n']) ?></b></header>
      <p class="snd-figure"><strong><?= operator_report_num($b['n']) ?></strong> پیام <span><?= operator_report_num($b['p']) ?> پارت</span></p>
      <?= $b['n'] > 0 ? sender_report_status_bar($b) : '' ?>
      <dl class="snd-statuses">
        <?php foreach (SENDER_REPORT_GROUPS as $key => [$groupLabel]): if ($b['groups'][$key][0] === 0) continue; ?>
        <div><dt><i class="snd-dot is-<?= $key ?>"></i><?= e($groupLabel) ?></dt><dd><?= operator_report_num($b['groups'][$key][0]) ?></dd></div>
        <?php endforeach; ?>
      </dl>
      <ul class="snd-gw-ops">
        <?php foreach (SENDER_REPORT_OPERATORS as $op => $label): if (empty($b['ops'][$op][0])) continue; ?>
        <li title="<?= e($label) ?>"><?= sender_report_operator_mark($op, 16) ?><span class="sr-only"><?= e($label) ?></span><?= operator_report_num($b['ops'][$op][0]) ?></li>
        <?php endforeach; ?>
      </ul>
    </article>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($admin || $openSender === null): ?>
<div class="card cc-card">
  <h2><?= $kind === 'user' ? ($openSender !== null ? 'کاربران این شماره' : 'کاربران') : ($openUser !== null ? 'شماره‌های ' . e($openUser['name']) : 'شماره‌های فرستنده') ?></h2>
  <div class="table-wrap"><table class="report-table cc-table snd-table" data-count-table data-cards data-noun="<?= $kind === 'user' ? 'کاربر' : 'شماره' ?>" data-search-label="<?= $kind === 'user' ? 'جست‌وجو در نام کاربر یا شرکت…' : ($admin ? 'جست‌وجوی شماره یا نام کاربر…' : 'جست‌وجوی شماره…') ?>">
    <thead><tr>
      <th data-sort="text" aria-sort="none"><?= $kind === 'user' ? 'کاربر' : 'شماره فرستنده' ?></th>
      <?php if ($withOther): ?><th data-sort="<?= $kind === 'user' ? 'num' : 'text' ?>" aria-sort="none"><?= $kind === 'user' ? 'تعداد شماره' : 'کاربر' ?></th><?php endif; ?>
      <?= str_replace('aria-sort="none">کل ارسال', 'aria-sort="descending">کل ارسال', $measureHeads()) ?>
    </tr></thead>
    <tbody>
    <?php foreach ($list as $key => $b):
        $key = (string)$key;
        if ($kind === 'user') {
            $u = $userName($data, (int)$key);
            $search = implode(' ', [$u['name'], $u['username'], $u['company'], $key]);
            $first = '<td data-v="' . e($u['name']) . '"><a class="snd-key" href="' . e($link(['view' => 'users', 'user_id' => report_user_param((int)$key)])) . '" title="شماره‌های این کاربر">' . e($u['name']) . '</a>'
                . ($u['company'] !== '' && $u['company'] !== $u['name'] ? '<small class="cc-user">' . e($u['company']) . '</small>' : '') . '</td>'
                . '<td class="num" data-v="' . count($b['senders']) . '">' . operator_report_num(count($b['senders'])) . '</td>';
        } else {
            $names = $admin ? array_map(static fn($uid): string => $userName($data, (int)$uid)['name'], array_keys($b['users'])) : [];
            $search = implode(' ', [$key, ...$names]);
            $first = '<td data-v="' . e($key) . '">' . ($key !== '' ? '<a class="snd-key" href="' . e($link(['sender' => $key])) . '" title="جزئیات این شماره"><bdi>' . e($key) . '</bdi></a>' : e(SENDER_REPORT_NO_SENDER)) . '</td>';
            if ($withOther) {
                $first .= '<td data-v="' . e($names[0] ?? '') . '">';
                foreach (array_slice(array_keys($b['users']), 0, 2) as $i => $uid) {
                    $first .= ($i ? '، ' : '') . '<a href="' . e($link(['view' => 'users', 'user_id' => report_user_param((int)$uid), 'sender' => null])) . '">' . e($names[$i]) . '</a>';
                }
                if (count($names) > 2) $first .= ' <small title="' . e(implode('، ', array_slice($names, 2, 30))) . '">و ' . to_persian_digits((string)(count($names) - 2)) . ' کاربر دیگر</small>';
                $first .= '</td>';
            }
        } ?>
      <tr data-search="<?= e(mb_strtolower($search)) ?>"><?= $first . $measures($b) ?></tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="12" class="empty-cell"><?= panel_empty_state('در این بازه ارسالی پیدا نشد', 'بازه‌ی تاریخ را بزرگ‌تر کنید یا فیلترها را بردارید.', null, 'send') ?></td></tr><?php endif; ?>
    </tbody>
    <?php if ($list): ?><tfoot><tr class="cc-total"><td>جمع کل</td><?php if ($withOther): ?><td class="num"><?= operator_report_num(count($kind === 'user' ? $total['senders'] : $total['users'])) ?></td><?php endif; ?><?= $measures($total) ?></tr></tfoot><?php endif; ?>
  </table></div>
  <?php if ($admin): ?>
  <p class="hint cc-note">«کل ارسال»: همه‌ی پیام‌هایی که به اپراتور رفته‌اند (تحویل‌شده + بدون گزارش تحویل + ناموفق)؛ پیام‌های در صف و لغوشده جزو آن نیستند. «ناموفق»: تحویل داده‌نشده، منقضی‌شده، رد شده، لیست سیاه و فرستنده نامعتبر. «درگاه خروجی»: درگاهی که پیام از آن خارج شده؛ پیام‌های در صف و ارسال‌های قدیمی درگاه ثبت‌شده ندارند.</p>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php if ($data['as_of'] !== null): ?><p class="hint snd-asof">آخرین به‌روزرسانی آمار: <span class="num"><?= jdate_from_utc($data['as_of']) ?></span></p><?php endif; ?>
<?php
    exit;
}

if (lazy_part_begin('daily')) {
    $data = $typed !== '' ? $load() : ['senders' => null];
    $daily = sender_report_daily_dataset(['vip' => $vip] + $scope, $admin, $hideRemoved, $from, $to,
        ['user_id' => $userId, 'gateway_id' => $gatewayId, 'senders' => sender_report_raw_senders($data['senders'], $admin)]);
    $periods = status_report_periods($from, $to, $daily['granularity']);
    $byPeriod = sender_report_fold($daily['rows'], 0);
    ?>
<div class="card snd-daily">
  <h2><?= $daily['granularity'] === 'day' ? 'ارسال هر روز' : 'ارسال هر ماه' ?></h2>
  <ul class="snd-legend"><?php foreach (SENDER_REPORT_OPERATORS as $op => $label): ?><li><i class="snd-dot snd-op-<?= $op ?>"></i><?= e($label) ?></li><?php endforeach; ?></ul>
  <?= sender_report_chart($periods, $byPeriod) ?>
  <div class="table-wrap"><table class="report-table cc-table snd-table" data-count-table data-cards data-noun="<?= $daily['granularity'] === 'day' ? 'روز' : 'ماه' ?>" data-search-label="جست‌وجوی تاریخ…">
    <thead><tr><th data-sort="text" aria-sort="descending">تاریخ</th><?= $measureHeads() ?></tr></thead>
    <tbody>
    <?php foreach (array_reverse($periods, true) as $key => $label): ?>
      <tr data-search="<?= e(report_latin_digits($label)) ?>"><td data-v="<?= e((string)$key) ?>"><?= e($label) ?></td><?= $measures($byPeriod[$key] ?? sender_report_bucket()) ?></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="cc-total"><td>جمع کل</td><?= $measures(sender_report_total($daily['rows'])) ?></tr></tfoot>
  </table></div>
</div>
<?php
    exit;
}

$users = $admin ? backend_list_users_summary() : [];
$gateways = $admin ? operator_report_gateway_options() : [];
$myLines = $admin ? [] : array_values(array_filter(allowed_originators($me), static fn($n) => $n !== '*'));
$extraStyles = ['/assets/css/reports.css', '/assets/css/count-reports.css', '/assets/css/sender-report.css'];
[$jy, $jm] = status_report_jalali($today);
$ranges = ['امروز' => [$today, $today], 'دیروز' => [$daysAgo(1), $daysAgo(1)], '۷ روز' => [$daysAgo(6), $today], '۳۰ روز' => [$daysAgo(29), $today], 'این ماه' => [status_report_gregorian($jy, $jm, 1), $today]];
require __DIR__ . '/../app/views/header.php';
?>
<?php if ($admin): ?>
<nav class="snd-views" aria-label="نوع گزارش">
  <?php foreach (['senders' => ['بر اساس شماره فرستنده', 'phone'], 'users' => ['بر اساس کاربر', 'users']] as $key => [$label, $icon]): ?>
  <a href="<?= e($link(['view' => $key === 'users' ? 'users' : null, 'user_id' => null, 'sender' => null])) ?>"<?= $key === $view ? ' class="is-on" aria-current="page"' : '' ?>><?= panel_icon($icon) ?><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>

<form method="get" class="card report-filters snd-filters" aria-label="فیلترهای گزارش">
  <?php if ($view === 'users'): ?><input type="hidden" name="view" value="users"><?php endif; ?>
  <div class="report-filter-grid">
    <label>شماره فرستنده
      <input type="text" name="sender" value="<?= e($typed) ?>" placeholder="همه یا بخشی از شماره" autocomplete="off"<?= $myLines ? ' list="sndLines"' : '' ?>>
      <?php if ($myLines): ?><datalist id="sndLines"><?php foreach ($myLines as $line): ?><option value="<?= e((string)$line) ?>"><?php endforeach; ?></datalist><?php endif; ?>
    </label>
    <?php if ($admin): ?>
    <label>کاربر
      <select name="user_id"><option value="0">همه</option><?= system_account_option($userFilter) ?>
        <?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"<?= $userFilter === (int)$u['id'] ? ' selected' : '' ?>><?= e((vip_is((int)$u['id']) ? '★ ' : '') . $u['username']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>درگاه خروجی
      <select name="gateway_id"><option value="">همه</option>
        <?php foreach ($gateways as $g): ?><option value="<?= $g['id'] ?>"<?= $gatewayId === $g['id'] ? ' selected' : '' ?>><?= e($g['name'] . ($g['status'] === 'archived' ? ' (بایگانی‌شده)' : '')) ?></option><?php endforeach; ?>
        <option value="0"<?= $gatewayId === 0 ? ' selected' : '' ?>><?= e(SENDER_REPORT_NO_GATEWAY) ?></option>
      </select>
    </label>
    <?= vip_filter_select($vip) ?>
    <?php endif; ?>
    <label>از تاریخ <?= jalali_date_select('from', $from) ?></label>
    <label>تا تاریخ <?= jalali_date_select('to', $to) ?></label>
  </div>
  <div class="report-actions">
    <button class="btn btn-primary"><?= panel_icon('search') ?> نمایش گزارش</button>
    <a class="btn" href="<?= e($link(['export' => 1])) ?>"><?= panel_icon('download') ?> دانلود اکسل (CSV)</a>
    <span class="snd-ranges"><?php foreach ($ranges as $label => [$f, $t]): ?><a href="<?= e($link([], false) . '&' . http_build_query(customer_counts_date_query($f, $t))) ?>"<?= $f === $from && $t === $to ? ' class="is-on" aria-current="true"' : '' ?>><?= e($label) ?></a><?php endforeach; ?></span>
  </div>
</form>

<?= lazy_part_placeholder('report', 520, 'در حال آماده‌سازی گزارش…', 'table') ?>
<?= lazy_part_placeholder('daily', 360, 'در حال آماده‌سازی آمار روزانه…', 'chart') ?>
<script src="<?= e(asset_url('/assets/js/count-reports.js')) ?>" defer></script>
<?php require __DIR__ . '/../app/views/footer.php'; ?>
