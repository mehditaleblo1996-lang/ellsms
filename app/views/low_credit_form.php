<?php
/**
 * The low-credit alert form, shared by the customer's profile (public/profile.php) and the admin's
 * customer page (public/users.php). Expects:
 *   $lowCreditPrefs    profile_notifications_get()
 *   $lowCreditDisabled 'disabled' or ''
 *   $lowCreditHidden   extra hidden fields, name => value
 */
$lcMode = low_credit_mode($lowCreditPrefs);
$lcDefault = low_credit_default();
// Fields of the «آستانه‌ی اختصاصی» choice start from the default the customer has now.
$lcFields = $lcMode === 'default'
    ? ['threshold' => $lcDefault['threshold'], 'step_type' => $lcDefault['step_type'], 'step_value' => $lcDefault['step_value'], 'sms' => $lcDefault['sms'], 'email' => $lcDefault['email']]
    : ['threshold' => (int)$lowCreditPrefs['low_credit_threshold'], 'step_type' => (string)$lowCreditPrefs['low_credit_step_type'],
       'step_value' => (int)$lowCreditPrefs['low_credit_step_value'], 'sms' => (bool)$lowCreditPrefs['sms_alert_enabled'], 'email' => (bool)$lowCreditPrefs['email_alert_enabled']];
$lcDefaultLabel = $lcDefault['enabled']
    ? low_credit_limit_label($lcDefault['threshold'], $lcDefault['step_type'], $lcDefault['step_value'])
    : 'فعلاً خاموش';
?>
<form method="post" style="margin-top:var(--sp-3)" data-low-credit-form>
  <?= csrf_field() ?>
  <input type="hidden" name="do" value="profile_notifications">
  <?php foreach ($lowCreditHidden as $lcName => $lcValue): ?>
  <input type="hidden" name="<?= e($lcName) ?>" value="<?= e((string)$lcValue) ?>">
  <?php endforeach; ?>
  <div class="form-section">
    <div class="form-grid">
      <label>حد هشدار
        <select name="low_credit_mode" <?= $lowCreditDisabled ?>>
          <option value="default"<?= $lcMode === 'default' ? ' selected' : '' ?>>پیش‌فرض سامانه (<?= e($lcDefaultLabel) ?>)</option>
          <option value="custom"<?= $lcMode === 'custom' ? ' selected' : '' ?>>آستانه‌ی اختصاصی</option>
          <option value="off"<?= $lcMode === 'off' ? ' selected' : '' ?>>خاموش</option>
        </select>
      </label>
      <label data-low-credit-custom>آستانه‌ی اعتبار کم (ریال) <input type="text" name="low_credit_threshold" class="ltr" inputmode="numeric" value="<?= e((string)$lcFields['threshold']) ?>" <?= $lowCreditDisabled ?>></label>
      <?php
      [$lcsPrefix, $lcsType, $lcsValue, $lcsDisabled, $lcsAttr] = ['low_credit_', $lcFields['step_type'], $lcFields['step_value'], $lowCreditDisabled, 'data-low-credit-custom'];
      require __DIR__ . '/low_credit_step_fields.php';
      ?>
    </div>
  </div>
  <div class="form-section">
    <h3 class="subsection-title">کانال‌ها و گیرنده‌ی اعلان</h3>
    <div class="form-grid">
      <label class="check" data-low-credit-custom><input type="checkbox" name="sms_alert_enabled" value="1"<?= $lcFields['sms'] ? ' checked' : '' ?> <?= $lowCreditDisabled ?>> اعلان پیامکی</label>
      <label class="check" data-low-credit-custom><input type="checkbox" name="email_alert_enabled" value="1"<?= $lcFields['email'] ? ' checked' : '' ?> <?= $lowCreditDisabled ?>> اعلان ایمیلی</label>
      <label class="span-2">موبایل اعلان <input type="text" name="alert_mobile" class="ltr" inputmode="tel" value="<?= e((string)$lowCreditPrefs['alert_mobile']) ?>" maxlength="20" <?= $lowCreditDisabled ?>></label>
      <label class="span-2">ایمیل اعلان <input type="email" name="alert_email" class="ltr" value="<?= e((string)$lowCreditPrefs['alert_email']) ?>" maxlength="190" <?= $lowCreditDisabled ?>></label>
    </div>
    <p class="hint">موبایل و ایمیل خالی = همان موبایل و ایمیل صاحب حساب. اعلان داخل پنل همیشه ثبت می‌شود. هزینه‌ی پیامک هشدار از اعتبار حساب کسر می‌شود و در گزارش مالی می‌آید؛ خود پیامک در گزارش ارسال نمایش داده نمی‌شود.</p>
  </div>
  <?php if ($lowCreditDisabled === ''): ?><div class="form-actions"><button class="btn btn-primary">ذخیره‌ی تنظیمات</button></div><?php endif; ?>
</form>
<script>
document.querySelectorAll('[data-low-credit-form]').forEach(function (form) {
  var mode = form.elements.low_credit_mode;
  function sync() {
    form.querySelectorAll('[data-low-credit-custom]').forEach(function (el) { el.style.display = mode.value === 'custom' ? '' : 'none'; });
  }
  mode.addEventListener('change', sync);
  sync();
});
</script>
