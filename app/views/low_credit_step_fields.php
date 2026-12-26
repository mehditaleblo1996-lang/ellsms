<?php
/**
 * «تکرار هشدار»: the step fields of a low-credit limit, shared by low_credit_form.php and the platform
 * default on public/alerts.php. Expects:
 *   $lcsPrefix    'low_credit_' or 'low_credit_default_' (the limit's own field is {prefix}threshold)
 *   $lcsType      a LOW_CREDIT_STEP_TYPES key
 *   $lcsValue     Rial or percent
 *   $lcsDisabled  'disabled' or ''
 *   $lcsAttr      extra attribute of every field (low_credit_form.php shows and hides by it), or ''
 */
?>
<label <?= $lcsAttr ?>>تکرار هشدار
  <select name="<?= e($lcsPrefix) ?>step_type" data-low-credit-step="<?= e($lcsPrefix) ?>" <?= $lcsDisabled ?>>
    <?php foreach (LOW_CREDIT_STEP_TYPES as $lcsKey => $lcsLabel): ?>
    <option value="<?= e($lcsKey) ?>"<?= $lcsType === $lcsKey ? ' selected' : '' ?>><?= e($lcsLabel) ?></option>
    <?php endforeach; ?>
  </select>
</label>
<label <?= $lcsAttr ?> data-low-credit-step-for="amount">فاصله‌ی هشدارها (ریال) <input type="text" name="<?= e($lcsPrefix) ?>step_amount" class="ltr" inputmode="numeric" placeholder="5000000" value="<?= $lcsType === 'amount' ? $lcsValue : '' ?>" <?= $lcsDisabled ?>></label>
<label <?= $lcsAttr ?> data-low-credit-step-for="percent">فاصله‌ی هشدارها (درصد از حد هشدار) <input type="number" name="<?= e($lcsPrefix) ?>step_percent" class="ltr" min="<?= LOW_CREDIT_MIN_STEP_PERCENT ?>" max="99" placeholder="25" value="<?= $lcsType === 'percent' ? $lcsValue : '' ?>" <?= $lcsDisabled ?>></label>
<p class="hint span-full" <?= $lcsAttr ?> data-low-credit-step-preview aria-live="polite"></p>
<script>
document.querySelectorAll('select[data-low-credit-step]:not([data-ready])').forEach(function (type) {
  type.dataset.ready = '1';
  var form = type.form, prefix = type.dataset.lowCreditStep;
  var limit = form.elements[prefix + 'threshold'], amount = form.elements[prefix + 'step_amount'], percent = form.elements[prefix + 'step_percent'];
  var preview = form.querySelector('[data-low-credit-step-preview]');
  function number(input) {
    return Number(input.value.replace(/[۰-۹٠-٩]/g, function (d) { return d.charCodeAt(0) & 15; }).replace(/\D/g, '')) || 0;
  }
  function sync() {
    form.querySelectorAll('[data-low-credit-step-for]').forEach(function (el) { el.hidden = el.dataset.lowCreditStepFor !== type.value; });
    var top = number(limit), step = type.value === 'amount' ? number(amount) : Math.floor(top * number(percent) / 100);
    if (type.value === 'none') {
      preview.textContent = 'زیر حد هشدار، حداکثر هر <?= to_persian_digits((string)low_credit_alert_period_hours()) ?> ساعت یک بار و تا <?= to_persian_digits((string)low_credit_alert_max_count()) ?> بار خبر داده می‌شود.';
      return;
    }
    if (top <= 0 || step <= 0) { preview.textContent = 'حد هشدار و فاصله را بنویسید تا مبلغ‌های هشدار نشان داده شود.'; return; }
    if (step >= top) { preview.textContent = 'فاصله باید کمتر از حد هشدار باشد.'; return; }
    if (type.value === 'amount' && Math.floor((top - 1) / step) >= <?= LOW_CREDIT_MAX_LEVELS ?>) {
      preview.textContent = 'فاصله خیلی کوچک است؛ حداکثر <?= to_persian_digits((string)LOW_CREDIT_MAX_LEVELS) ?> هشدار ممکن است.';
      return;
    }
    var levels = [];
    for (var level = top; level > 0; level -= step) levels.push(level.toLocaleString('fa-IR'));
    preview.textContent = 'وقتی اعتبار از هر یک از این مبلغ‌ها کمتر شود یک هشدار فرستاده می‌شود: ' + levels.join(' ، ') + ' ریال.';
  }
  [type, limit, amount, percent].forEach(function (el) { el.addEventListener('input', sync); });
  sync();
});
</script>
