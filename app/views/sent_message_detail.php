<?php
/**
 * The detail drawer's content for one sent message (public/reports-v2.php ?_part=detail).
 * Expects $m = sent_report_find() (null: not found or not visible), $isAdmin, $canHide.
 */
if ($m === null): ?>
  <div class="report-detail">
    <h2>پیام پیدا نشد</h2>
    <p class="hint">این پیام وجود ندارد یا در دسترس حساب شما نیست.</p>
  </div>
<?php return; endif;

$status = (string)$m['report_status'];
// Delivery states only for admins and customers on delivery-based billing (sent_report_show_delivery()).
$showDelivery = sent_report_show_delivery();
$content = (string)($m['content'] ?? '');
$failed = $status === 'failed';
$deliveryAt = $m['delivered_at'] ?? null;
$checkedAt = $m['delivery_checked_at'] ?? null;
$error = trim((string)($m['error_message'] ?? ''));
$errorCode = trim((string)($m['error_code'] ?? ''));
// A recipient the gateway turned down carries the provider's own code and text. Customers get a plain
// reason; admins get those plus the provider's full answer (provider_response) below.
if (!$isAdmin && $failed && $m['source'] === 'attempt' && !empty($m['gateway_id'])) {
    $error = 'سرویس‌دهنده‌ی پیامک این پیام را نپذیرفت.';
    $errorCode = '';
}
$providerResponse = $isAdmin ? ($m['provider_response'] ?? null) : null;
$confirmationAdminOnly = ($m['reference_type'] ?? '') === LINE_OPTOUT_REF_TYPE;
// The platform's own messages are never in the customer's panel, so there is nothing to remove from it.
$platformMessage = $m['source'] === 'attempt' && attempt_is_admin_only($m);
$canHide = $canHide && !$confirmationAdminOnly && !$platformMessage;
$hiddenSource = ['bulk' => 'bulk_job', 'attempt' => 'attempt', 'legacy' => 'outbound'][$m['source']];
$hiddenId = $m['source'] === 'bulk' ? (int)$m['job_id'] : (int)$m['id'];
$isHidden = $canHide && hidden_messages_is_hidden($hiddenSource, $hiddenId);
$forwardLabels = ['pending' => 'در صف', 'processing' => 'در حال ارسال', 'delivered' => 'ارسال شد', 'failed' => 'ناموفق، تلاش دوباره', 'dead' => 'ناموفق', 'cancelled' => 'لغو شد'];

$field = static function (string $label, string $valueHtml): string {
    return '<div class="detail-field"><dt>' . e($label) . '</dt><dd>' . $valueHtml . '</dd></div>';
};
$text = static fn(?string $v, string $class = ''): string => ($v === null || trim($v) === '') ? '<span class="muted">—</span>'
    : ($class !== '' ? '<span class="' . $class . '">' . e($v) . '</span>' : e($v));

// Timeline: requested -> handed to the provider -> final state.
$steps = [['در صف / درخواست ثبت شد', sent_report_datetime($m['requested_at'] ?? null), true]];
if ($m['source'] === 'bulk') {
    $steps[] = ['تحویل به سرویس‌دهنده', sent_report_datetime($m['sent_at'] ?? null), !empty($m['sent_at'])];
} else {
    $steps[] = ['تحویل به سرویس‌دهنده', sent_report_datetime($m['sent_at'] ?? $m['requested_at'] ?? null), $status !== 'queued'];
}
if (!$showDelivery) {
    if ($failed) {
        $steps[] = ['ناموفق', sent_report_datetime($m['sent_at'] ?? $m['requested_at'] ?? null), true];
    } elseif ($status === 'cancelled') {
        $steps[] = ['لغو شد', '', true];
    }
} elseif ($status === 'delivered') {
    $steps[] = ['تحویل به گوشی گیرنده', sent_report_datetime($deliveryAt), true];
} elseif ($failed) {
    $steps[] = ['ناموفق', sent_report_datetime($checkedAt ?? $m['sent_at'] ?? null), true];
} elseif ($status === 'cancelled') {
    $steps[] = ['لغو شد', '', true];
} else {
    $steps[] = ['گزارش تحویل', 'هنوز نرسیده', false];
}
?>
<article class="report-detail">
  <header class="report-detail-head">
    <div>
      <span class="hint">پیام <span class="ltr"><?= e($m['ref']) ?></span> · <?= e($m['type_label']) ?></span>
      <h2>گزارش کامل پیام</h2>
    </div>
    <span class="badge badge-<?= e(sent_report_status_class($status)) ?>"><?= e($m['status_label']) ?></span>
  </header>
  <?php if ($isHidden): ?><p><?= hidden_messages_badge() ?></p><?php endif; ?>

  <section class="detail-message">
    <?php if ($confirmationAdminOnly): ?>
      <p class="hint">فقط برای مدیر — متن مورد انتظار تأیید درگاه (ثبت گزارش)، نه متن یا تأیید تحویل دریافت‌شده از درگاه.</p>
    <?php elseif ($platformMessage): ?>
      <p class="hint">فقط برای مدیر — این پیام سامانه است و در پنل مشتری نمایش داده نمی‌شود.</p>
    <?php endif; ?>
    <div class="detail-bubble" dir="auto"><?= $content !== '' ? e($content) : '<span class="muted">متن این پیام ثبت نشده است.</span>' ?></div>
    <div class="detail-message-meta">
      <span><?= to_persian_digits((string)$m['characters']) ?> نویسه</span>
      <span><?= to_persian_digits((string)$m['parts']) ?> پارت</span>
      <span class="ltr"><?= e($m['format']) ?></span>
    </div>
  </section>

  <section>
    <h3>مسیر پیام</h3>
    <dl class="detail-grid">
      <?= $field('فرستنده', $text(shared_line_mask((string)($m['originator'] ?? ''), $isAdmin), 'msisdn')) ?>
      <?= $field('گیرنده', $text($m['destination_display'], 'msisdn')) ?>
      <?= $field('اپراتور گیرنده', operator_label($m['operator_code'], $m['operator_name'], 18)) ?>
      <?= $field('کاربر', e($m['username']) . ($m['user_full_name'] !== '' ? ' <span class="muted">(' . e($m['user_full_name']) . ')</span>' : '')) ?>
      <?php if ($isAdmin && $m['for_users'] !== []): ?>
        <?= $field('برای کاربر', implode(' / ', array_map(static fn(int $id, string $name): string => '<a href="/users.php?edit=' . $id . '">' . e($name) . '</a>', array_keys($m['for_users']), $m['for_users']))) ?>
      <?php endif; ?>
      <?php if ($isAdmin): ?>
        <?= $field('درگاه', $text($m['gateway_name'])) ?>
        <?= $field('مسیر', $text($m['route_name'])) ?>
      <?php endif; ?>
      <?php $apiMessageId = $m['source'] === 'attempt' ? (api_message_ids_for_attempts([(int)$m['id']])[(int)$m['id']] ?? null) : null; ?>
      <?php if ($apiMessageId !== null): ?>
      <?= $field('شناسه‌ی API (همان id پاسخ ارسال)', $text($apiMessageId, 'ltr')) ?>
      <?php endif; ?>
      <?= $field('شناسه نزد سرویس‌دهنده', $text(isset($m['provider_message_id']) ? (string)$m['provider_message_id'] : null, 'ltr')) ?>
      <?php if ($isAdmin): ?>
      <?php /* The provider's own code is for admins only; a customer sees the delivery state alone. */ ?>
      <?= $field('کد سرویس‌دهنده', !empty($m['provider_status']) ? $text(gateway_provider_status_label(isset($m['gateway_id']) ? (int)$m['gateway_id'] : null, (string)$m['provider_status']))
          : '<span class="muted">—</span>') ?>
      <?php endif; ?>
      <?php if ($showDelivery && !empty($m['delivery_status'])): ?>
      <?= $field('وضعیت تحویل', e(report_delivery_status_label((string)$m['delivery_status']))) ?>
      <?php endif; ?>
    </dl>
  </section>

  <section>
    <h3>زمان‌ها</h3>
    <ol class="detail-timeline">
      <?php foreach ($steps as [$label, $when, $done]): ?>
        <li class="<?= $done ? 'is-done' : 'is-waiting' ?><?= $done && $failed && $label === 'ناموفق' ? ' is-failed' : '' ?>">
          <strong><?= e($label) ?></strong><span class="num"><?= $when !== '' ? $when : '—' ?></span>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php if ($showDelivery && isset($m['delivery_attempts']) && (int)$m['delivery_attempts'] > 0): ?>
      <p class="hint">وضعیت تحویل <?= to_persian_digits((string)(int)$m['delivery_attempts']) ?> بار از سرویس‌دهنده استعلام شده؛ آخرین بار <?= sent_report_datetime($checkedAt) ?: '—' ?>.</p>
    <?php endif; ?>
  </section>

  <?php if ($failed && ($error !== '' || $errorCode !== '')): ?>
  <section>
    <h3>علت خطا</h3>
    <p class="flash flash-error detail-error"><?= $errorCode !== '' ? '<span class="ltr">' . e($errorCode) . '</span> — ' : '' ?><?= e($error !== '' ? $error : 'جزئیاتی ثبت نشده است.') ?></p>
  </section>
  <?php endif; ?>

  <?php if (is_array($providerResponse)): ?>
  <section class="detail-provider-response">
    <h3>پاسخ کامل سرویس‌دهنده <span class="badge">فقط مدیر</span></h3>
    <dl class="detail-grid">
      <?= $field('HTTP', '<span class="ltr">' . e((string)(int)$providerResponse['http_status']) . '</span>') ?>
      <?= $field('نتیجه', '<span class="ltr">' . e((string)$providerResponse['normalized_outcome']) . '</span>') ?>
      <?= $field('کد خطای سرویس‌دهنده', $text($providerResponse['provider_error_code'] ?? null, 'ltr')) ?>
      <?= $field('شرح خطا', $text($providerResponse['provider_error_detail'] ?? null)) ?>
      <?= $field('زمان پاسخ', e(sent_report_datetime($providerResponse['created_at'] ?? null) ?: '—')) ?>
      <?= $field('شناسه‌ی ثبت', '<span class="ltr">#' . (int)$providerResponse['id'] . '</span>') ?>
    </dl>
    <pre class="ltr" dir="ltr" style="white-space:pre-wrap;word-break:break-all;max-height:320px;overflow:auto;padding:10px;border-radius:8px;background:var(--surface-2, rgba(127,127,127,.08));font-size:12px;"><?= e((string)$providerResponse['raw_response'] !== '' ? (string)$providerResponse['raw_response'] : '(پاسخ خالی — درخواست به سرویس‌دهنده نرسید)') ?></pre>
  </section>
  <?php endif; ?>

  <?php
    // «X پارت × قیمت = مبلغ، کسر شد / برگشت شد» (sent_report_cost_breakdown(): read from the stored charge,
    // refund and frozen price — never re-priced against today's tariff).
    $cost = $m['cost_breakdown'];
    $costBadge = ['charged' => 'sent', 'refunded' => 'delivered', 'partly_refunded' => 'delivered', 'refund_pending' => 'pending',
                  'not_charged' => 'cancelled', 'reserved' => 'pending', 'debt' => 'failed'][$cost['state']] ?? 'unknown';
    $rial = static fn(int $n): string => to_persian_digits(number_format($n)) . ' ریال';
    $formula = sent_report_cost_formula($cost);
  ?>
  <section class="detail-cost">
    <h3>هزینه و پیگیری</h3>
    <?php if ($formula !== ''): ?>
      <p class="detail-cost-formula" style="font-size:1.05em;margin:4px 0 10px"><strong><?= e($formula) ?></strong>
        <span class="badge badge-<?= e($costBadge) ?>"><?= e($cost['label']) ?></span></p>
    <?php else: ?>
      <p style="margin:4px 0 10px"><span class="badge badge-<?= e($costBadge) ?>"><?= e($cost['label']) ?></span></p>
    <?php endif; ?>
    <?php if ($cost['note'] !== ''): ?><p class="hint"><?= e($cost['note']) ?></p><?php endif; ?>
    <dl class="detail-grid">
      <?= $field('تعداد پارت', to_persian_digits((string)$cost['parts'])) ?>
      <?= $field('قیمت هر پارت', $cost['unit_millicredits'] !== null ? to_persian_digits(report_format_millicredits((int)$cost['unit_millicredits'])) . ' ریال <span class="muted">(قیمت زمان ارسال)</span>' : '<span class="muted">ثبت نشده</span>') ?>
      <?= $field('مبلغ کسرشده', $cost['charged'] !== null ? $rial((int)$cost['charged']) : ($cost['state'] === 'reserved' && $cost['formula_amount'] !== null ? $rial((int)$cost['formula_amount']) . ' <span class="muted">(رزرو)</span>' : '<span class="muted">ثبت نشده</span>')) ?>
      <?php if ($cost['refunded'] > 0): ?>
        <?= $field('مبلغ برگشتی', $rial((int)$cost['refunded']) . ($cost['refunded_at'] ? ' <span class="muted">(' . e(jdate_from_utc((string)$cost['refunded_at'])) . ')</span>' : '')) ?>
        <?= $field('هزینه‌ی نهایی', $rial((int)$cost['net'])) ?>
      <?php endif; ?>
      <?php if ($m['source'] === 'bulk'): ?>
        <?= $field('ارسال حجیم', '<a href="/messages/bulk-jobs?id=' . (int)$m['job_id'] . '">#' . to_persian_digits((string)(int)$m['job_id']) . ' ' . e((string)($m['job_title'] ?? '')) . '</a>') ?>
      <?php elseif ($m['source'] === 'attempt' && ($m['reference_type'] ?? '') === 'schedule'): ?>
        <?= $field('زمان‌بندی', '<a href="/schedules.php">#' . e((string)($m['reference_id'] ?? '')) . '</a>') ?>
      <?php endif; ?>
      <?php if ($showDelivery && $m['dlr_forward'] !== null): $fw = $m['dlr_forward']; ?>
        <?= $field('ارسال گزارش تحویل به URL شما', e($forwardLabels[$fw['status']] ?? (string)$fw['status'])
            . ((int)$fw['http_status'] > 0 ? ' <span class="muted ltr">HTTP ' . (int)$fw['http_status'] . '</span>' : '')
            . ((int)$fw['attempt_count'] > 1 ? ' <span class="muted">(' . to_persian_digits((string)(int)$fw['attempt_count']) . ' تلاش)</span>' : '')) ?>
      <?php endif; ?>
    </dl>
  </section>

  <footer class="report-detail-actions">
    <?php if ($showDelivery && $m['source'] === 'attempt'): ?><a class="btn btn-sm" href="/message-detail.php?attempt=<?= (int)$m['id'] ?>">تاریخچه‌ی کامل تحویل</a><?php endif; ?>
    <?php if ($showDelivery && $m['source'] === 'bulk'): ?><a class="btn btn-sm" href="/message-detail.php?job=<?= (int)$m['job_id'] ?>">تاریخچه‌ی تحویل این ارسال حجیم</a><?php endif; ?>
    <?php if ($canHide): ?>
      <?= hidden_messages_admin_button($hiddenSource, $hiddenId, $isHidden) ?>
      <?php if ($m['source'] === 'bulk'): ?><span class="hint">حذف و بازگردانی برای کل این ارسال حجیم انجام می‌شود.</span><?php endif; ?>
    <?php endif; ?>
  </footer>
</article>
