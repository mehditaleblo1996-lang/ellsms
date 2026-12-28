<?php
/**
 * ELLSMS — Platform Admin -> state of every background service, scheduled job and infrastructure check
 * (app/ServiceStatus.php, docs/system-status.md).
 *
 * PLATFORM ADMIN ONLY. Read-only: a light shell whose content is one lazy part, re-fetched in place
 * while the tab is visible. Alerts about what is shown here come from the health-watchdog container.
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Scheduler.php';
require_once __DIR__ . '/../app/ServiceStatus.php';
$me = require_admin();
$pageTitle = 'وضعیت سرویس‌ها';
$active = 'system_status';

const SYSTEM_STATUS_POLL_SECONDS = 15;

if (lazy_part_begin('live')) {
    $db = db();
    $now = new DateTimeImmutable();
    $num = static fn(int $n): string => to_persian_digits(number_format($n));
    $ago = static fn(?int $s): string => $s === null ? '—' : queue_monitor_age_label(max(0, $s)) . ' پیش';
    $took = static fn(int $ms): string => $ms < 1000 ? $num($ms) . ' میلی‌ثانیه' : queue_monitor_age_label((int)round($ms / 1000));
    $badge = static fn(string $class, string $text): string => '<span class="badge badge-' . $class . '">' . e($text) . '</span>';

    $services = service_status_all($db);
    $jobs = service_status_jobs($now);
    $checks = service_status_saved_checks($db);
    $watchdogAge = service_status_watchdog_age($db);
    $watchdogDead = $watchdogAge === null || $watchdogAge > 600;
    $queues = queue_monitor_snapshot()['queues'];
    $openAlerts = count(AlertManager::activeIncidents());

    $should = array_filter($services ?? [], static fn($s) => $s['state'] !== 'off');
    $badServices = array_filter($should, static fn($s) => in_array($s['state'], ['down', 'warn'], true));
    $badJobs = array_filter($jobs, static fn($j) => in_array($j['state'], ['failed', 'late'], true));
    $badChecks = array_filter($checks, static fn($c) => (int)$c['ok'] === 0 && (int)$c['age'] <= 600);
    $problems = count($badServices) + count($badJobs) + count($badChecks) + ($watchdogDead ? 1 : 0);
    $stateFa = ['ok' => ['ok', 'سالم'], 'busy' => ['processing', 'مشغول'], 'warn' => ['failed', 'مشکل دارد'], 'down' => ['failed', 'متوقف'],
        'off' => ['unknown', 'خاموش'], 'unknown' => ['pending', 'منتظر گزارش']];
    $jobFa = ['ok' => ['ok', 'موفق'], 'running' => ['processing', 'در حال اجرا'], 'failed' => ['failed', 'ناموفق'], 'late' => ['failed', 'عقب افتاده'], 'never' => ['unknown', 'هنوز اجرا نشده']];
    ?>
    <?php if ($services === null): ?>
      <div class="flash flash-error">جدول وضعیت سرویس‌ها هنوز ساخته نشده است؛ مایگریشن <bdi class="ltr">2027_01_06_service_status.sql</bdi> باید اجرا شود (<bdi class="ltr">./deploy.sh</bdi> این کار را می‌کند).</div>
    <?php elseif ($problems === 0): ?>
      <div class="flash flash-success">همه‌چیز سالم است.</div>
    <?php else: ?>
      <div class="flash flash-error"><strong><?= $num($problems) ?> مورد نیاز به بررسی دارد.</strong>
        <?= e(implode('، ', array_merge(
            array_map(static fn($s) => $s['def']['label'], array_values($badServices)),
            array_map(static fn($j) => $j['title'], array_values($badJobs)),
            array_map(static fn($c) => (string)$c['title'], array_values($badChecks))))) ?></div>
    <?php endif; ?>
    <?php if ($watchdogDead): ?>
      <div class="flash flash-error">پایش زیرساخت (<bdi class="ltr">health-watchdog</bdi>) <?= $watchdogAge === null ? 'هنوز گزارشی نداده است' : 'از ' . e($ago($watchdogAge)) . ' گزارشی نداده است' ?>؛ تا وقتی کار نکند هشدار این صفحه به تلگرام نمی‌رود. بررسی: <bdi class="ltr">docker compose ps health-watchdog</bdi></div>
    <?php endif; ?>

    <div class="grid grid-4" style="margin-bottom:16px">
      <div class="stat stat-accent"><div class="stat-label">سرویس سالم</div><div class="stat-value"><?= $num(count(array_filter($should, static fn($s) => in_array($s['state'], ['ok', 'busy'], true)))) ?> <span class="hint">از <?= $num(count($should)) ?></span></div></div>
      <div class="stat"><div class="stat-label">جاب ناموفق یا عقب‌افتاده</div><div class="stat-value<?= $badJobs !== [] ? ' qm-warn-text' : '' ?>"><?= $num(count($badJobs)) ?> <span class="hint">از <?= $num(count($jobs)) ?></span></div></div>
      <div class="stat"><div class="stat-label">مشکل زیرساخت</div><div class="stat-value<?= $badChecks !== [] ? ' qm-warn-text' : '' ?>"><?= $num(count($badChecks)) ?> <span class="hint">از <?= $num(count($checks)) ?></span></div></div>
      <div class="stat"><div class="stat-label"><a href="/admin/alerts">هشدار باز</a></div><div class="stat-value<?= $openAlerts > 0 ? ' qm-warn-text' : '' ?>"><?= $num($openAlerts) ?></div></div>
    </div>

    <?php if ($services !== null): ?>
    <div class="card">
      <h2>سرویس‌ها</h2>
      <div class="table-wrap"><table class="ss-table">
        <thead><tr><th>سرویس</th><th>وضعیت</th><th>نسخه‌ها</th><th>آخرین گزارش</th><th>روشن از</th><th>حافظه</th><th>صف</th><th>خطاها</th></tr></thead>
        <tbody>
        <?php foreach ($services as $name => $s): [$class, $text] = $stateFa[$s['state']]; $i = $s['instances'][0] ?? null; ?>
          <tr<?= in_array($s['state'], ['down', 'warn'], true) ? ' class="qm-row-warn"' : '' ?>>
            <td class="ss-name"><strong><?= e($s['def']['label']) ?></strong> <bdi class="ltr hint"><?= e($name) ?></bdi><div class="hint"><?= e($s['def']['does']) ?></div></td>
            <td><?= $badge($class, $text) ?><?php if ($s['reason'] !== ''): ?><div class="ss-reason"><?= e($s['reason']) ?></div><?php endif; ?>
              <?php if (in_array($s['state'], ['down', 'warn'], true)): ?><div class="ss-reason"><bdi class="ltr">docker compose logs --tail=100 <?= e($name) ?></bdi></div><?php endif; ?></td>
            <td><?= $s['state'] === 'off' ? '—' : $num($s['alive']) . ($s['expected'] !== null ? ' از ' . $num($s['expected']) : '') ?>
              <?php if ($i !== null && preg_match('/^processes=(\d+)(?:\/(\d+))?$/', (string)$i['detail'], $p)): ?><div class="hint"><?= $num((int)$p[1]) ?> پردازش هم‌زمان</div><?php endif; ?>
              <?php if ($i !== null && preg_match('/^job=(.+)$/', (string)$i['detail'], $p)): ?><div class="hint">در حال اجرای <?= e($jobs[$p[1]]['title'] ?? $p[1]) ?></div><?php endif; ?></td>
            <td><?= $i !== null ? e($ago((int)$i['age'])) : '—' ?></td>
            <td><?= $i !== null && $i['uptime'] !== null && $s['alive'] > 0 ? e(queue_monitor_age_label((int)$i['uptime'])) : '—' ?><?php if ($i !== null && $i['code_rev'] !== ''): ?><div class="hint">کد <bdi class="ltr"><?= e($i['code_rev']) ?></bdi></div><?php endif; ?></td>
            <td><?= $i !== null && (int)$i['memory_mb'] > 0 ? $num((int)array_sum(array_column($s['instances'], 'memory_mb'))) . ' مگابایت' : '—' ?></td>
            <td><?php $any = false; foreach ($s['def']['queues'] as $q): if (($row = $queues[$q] ?? null) === null) continue; $any = true; ?>
              <div class="hint"><?= e(queue_monitor_definitions()[$q]['label']) ?>: <?= $num((int)$row['ready']) ?><?= $row['oldest_age'] !== null && $row['ready'] > 0 ? ' (' . e(queue_monitor_age_label($row['oldest_age'])) . ')' : '' ?></div>
            <?php endforeach; ?><?= $any ? '' : '—' ?></td>
            <td><?php $errors = (int)array_sum(array_column($s['instances'], 'errors')); $last = null;
                foreach ($s['instances'] as $x) if ($x['last_error'] !== '' && ($last === null || (int)$x['error_age'] < (int)$last['error_age'])) $last = $x; ?>
              <?= $i === null ? '—' : $num($errors) ?><?php if ($last !== null): ?><div class="ss-error"><?= e($ago((int)$last['error_age'])) ?>: <bdi><?= e(mb_substr((string)$last['last_error'], 0, 200)) ?></bdi></div><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <p class="hint">«روشن از» و «خطاها» از آخرین روشن شدن سرویس حساب می‌شوند؛ بعد از هر دیپلوی از نو شروع می‌شوند. عدد صف، موارد آماده‌ی همان لحظه است.</p>
    </div>

    <div class="card">
      <h2>کارهای تکراری داخل سرویس‌ها</h2>
      <p class="muted">کارهایی که خود سرویس‌ها مدام انجام می‌دهند، مثل چک کردن اعتبار مشتری‌ها.</p>
      <?php $passes = [];
      foreach ($services as $name => $s) foreach ($s['instances'] as $x) foreach ($x['passes'] as $pass => $p) {
          if (!isset($passes[$pass . '|' . $name]) || (int)$p['at'] > (int)$passes[$pass . '|' . $name][2]['at']) $passes[$pass . '|' . $name] = [$pass, $s['def']['label'], $p];
      } ?>
      <div class="table-wrap"><table>
        <thead><tr><th>کار</th><th>سرویس</th><th>آخرین اجرا</th><th>مدت</th><th>نتیجه</th></tr></thead>
        <tbody>
        <?php foreach ($passes as [$pass, $label, $p]): ?>
          <tr><td><?= e(service_status_pass_label((string)$pass)) ?></td><td><?= e($label) ?></td><td><?= e($ago(time() - (int)$p['at'])) ?></td><td><?= e($took((int)$p['ms'])) ?></td>
            <td><?= $p['ok'] ? $badge('ok', 'موفق') : $badge('failed', $num((int)$p['fails']) . ' خطای پیاپی') ?></td></tr>
        <?php endforeach; ?>
        <?php if ($passes === []): ?><tr><td colspan="5" class="muted">هنوز گزارشی نرسیده است.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <?php endif; ?>

    <div class="card">
      <h2>جاب‌های زمان‌بندی‌شده</h2>
      <p class="muted">زمان‌بند این‌ها را یکی‌یکی اجرا می‌کند؛ تا وقتی یک جاب سنگین مثل بکاپ تمام نشود، بقیه صبر می‌کنند.</p>
      <div class="table-wrap"><table class="ss-table">
        <thead><tr><th>جاب</th><th>زمان اجرا</th><th>وضعیت</th><th>آخرین شروع</th><th>مدت</th><th>آخرین موفقیت</th><th>خروجی</th></tr></thead>
        <tbody>
        <?php foreach ($jobs as $name => $j): [$class, $text] = $jobFa[$j['state']]; $r = $j['run']; ?>
          <tr<?= in_array($j['state'], ['failed', 'late'], true) ? ' class="qm-row-warn"' : '' ?>>
            <td class="ss-name"><strong><?= e($j['title']) ?></strong><div class="hint"><bdi class="ltr"><?= e($name) ?></bdi></div></td>
            <td><?= isset($j['every']) ? 'هر ' . e(queue_monitor_age_label((int)$j['every'])) : 'هر روز <bdi class="ltr">' . e(to_persian_digits((string)$j['daily'])) . '</bdi>' ?></td>
            <td><?= $badge($class, $text) ?><?php if ((int)($r['consecutive_failures'] ?? 0) > 1): ?><div class="ss-reason"><?= $num((int)$r['consecutive_failures']) ?> بار پشت سر هم</div><?php endif; ?></td>
            <td class="ltr"><?= $r !== null && $r['last_started_at'] ? jdate((string)$r['last_started_at']) : '—' ?></td>
            <td><?= $r !== null && $r['last_duration_ms'] !== null ? e($took((int)$r['last_duration_ms'])) : '—' ?></td>
            <td class="ltr"><?= $r !== null && $r['last_success_at'] ? jdate((string)$r['last_success_at']) : '—' ?></td>
            <td><?php if ($r !== null && trim((string)$r['last_output']) !== ''): ?><details data-ss-job="<?= e($name) ?>"<?= $j['state'] === 'failed' ? ' open' : '' ?>><summary>دیدن</summary><pre class="ss-output"><?= e(trim(mb_strcut(mb_scrub((string)$r['last_output']), -1500))) ?></pre></details><?php else: ?>—<?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <p class="hint">اجرای دستی یک جاب روی سرور: <bdi class="ltr">make scheduler-run JOB=backup</bdi></p>
    </div>

    <div class="card">
      <h2>زیرساخت</h2>
      <p class="muted">آخرین نتیجه‌ی پایش دیتابیس، دیسک، شبکه، ساعت سرور، صف‌ها و فشار روی سرور<?= $watchdogAge !== null ? ' (' . e($ago($watchdogAge)) . ')' : '' ?>.</p>
      <div class="table-wrap"><table class="ss-table">
        <thead><tr><th>مورد</th><th>وضعیت</th><th>از کی</th><th>جزئیات</th></tr></thead>
        <tbody>
        <?php foreach ($checks as $c): $old = (int)$c['age'] > 600; $bad = (int)$c['ok'] === 0; ?>
          <tr<?= $bad && !$old ? ' class="qm-row-warn"' : '' ?>>
            <td class="ss-name"><strong><?= e((string)$c['title']) ?></strong><div class="hint"><bdi class="ltr"><?= e((string)$c['check_key']) ?></bdi></div></td>
            <td><?= $old ? $badge('unknown', 'قدیمی') : ($bad ? $badge('failed', $c['severity'] === 'warning' ? 'هشدار' : 'بحرانی') : $badge('ok', 'سالم')) ?></td>
            <td><?= e($ago((int)$c['lasted'])) ?></td>
            <td><?= nl2br(e((string)$c['detail'])) ?: '—' ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if ($checks === []): ?><tr><td colspan="4" class="muted">هنوز نتیجه‌ای ثبت نشده است.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <?php
    exit;
}

require __DIR__ . '/../app/views/header.php';
?>

<div class="card qm-head">
  <div>
    <h2 style="margin-bottom:4px"><span class="qm-live-dot" aria-hidden="true"></span> وضعیت لحظه‌ای سرویس‌ها و جاب‌ها</h2>
    <p class="muted" style="margin:0">هر <?= to_persian_digits((string)SYSTEM_STATUS_POLL_SECONDS) ?> ثانیه به‌روز می‌شود. اگر سرویسی از کار بیفتد، حدود ۳ تا ۵ دقیقه بعد در تلگرام هشدار می‌آید و بعد از درست شدن هم خبر داده می‌شود.</p>
  </div>
  <a class="btn btn-sm" href="/admin/queue/monitor">مانیتورینگ صف‌ها</a>
</div>

<?= lazy_part_live_placeholder('live', SYSTEM_STATUS_POLL_SECONDS, 420, shape: 'table') ?>

<script>
// An output opened by the admin stays open when the content is refreshed.
(function () {
  var box = document.querySelector('[data-lazy-part="live"]'), choice = {};
  box.addEventListener('click', function (event) {
    var details = event.target.closest('summary') && event.target.closest('[data-ss-job]');
    if (details) choice[details.getAttribute('data-ss-job')] = !details.open;
  });
  box.addEventListener('lazy-part:loaded', function () {
    box.querySelectorAll('[data-ss-job]').forEach(function (details) {
      var name = details.getAttribute('data-ss-job');
      if (name in choice) details.open = choice[name];
    });
  });
})();
</script>

<?php require __DIR__ . '/../app/views/footer.php'; ?>
