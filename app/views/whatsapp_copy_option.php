<?php
/**
 * «به واتس‌اپ هم بفرست» on the SMS send pages and the shared-OTP box (docs/whatsapp-service.md). Posts
 * `whatsapp` and `whatsapp_ack`, read by app/WhatsApp.php's wa_copy_* functions.
 *
 * Expects: $me, and $waCopyKind ('otp' | 'notify'). Renders nothing for an account that cannot use it.
 */
if (wa_copy_offered($me)):
    $waCopyPrice = wa_price(wa_user_config($me), $waCopyKind, false);
    $waCopyThreshold = tg_setting_int('wa_promo_warn_threshold', 30);
?>
<div class="wa-copy">
  <label class="check composer-check">
    <input type="checkbox" name="whatsapp" value="1"<?= wa_copy_requested() ? ' checked' : '' ?>>
    به واتس‌اپ گیرندگان هم بفرست
  </label>
  <p class="hint composer-line-hint">پیامک مثل همیشه ارسال می‌شود و همان متن از شماره‌ی واتس‌اپ خودتان هم می‌رود. هزینه‌ی واتس‌اپ:
    <?= to_persian_digits(number_format($waCopyPrice)) ?> ریال برای هر پیام ارسال‌شده، جدا از هزینه‌ی پیامک.</p>
  <?php if ($waCopyKind !== 'otp'): ?>
  <label class="check composer-check">
    <input type="checkbox" name="whatsapp_ack" value="1"<?= !empty($_POST['whatsapp_ack']) ? ' checked' : '' ?>>
    ریسک مسدود شدن شماره را می‌پذیرم (بیش از <?= to_persian_digits((string)$waCopyThreshold) ?> گیرنده)
  </label>
  <?php endif; ?>
</div>
<?php endif; ?>
