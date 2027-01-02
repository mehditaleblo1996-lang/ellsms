<?php
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/Registration.php';
require_once __DIR__ . '/../app/NotificationCenter.php';
$me = require_admin();
$pageTitle = 'تنظیمات';
$active = 'settings';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = $_POST['do'] ?? 'general';

    if ($do === 'general') {
        set_setting('api_base_url',       backend_api_normalize_base_url((string)($_POST['api_base_url'] ?? '')));
        set_setting('default_originator', trim($_POST['default_originator'] ?? ''));
        audit((int)$me['id'], 'settings.update');
        flash('success', 'تنظیمات ذخیره شد.');
    }

    if ($do === 'registration') {
        $mode = (string)($_POST['registration_mode'] ?? 'approval');
        if (!in_array($mode, ['closed','approval','auto_after_otp'], true)) $mode = 'approval';
        $rawMobiles = (string)($_POST['registration_admin_mobiles'] ?? '');
        $parts = preg_split('/[\s,;]+/u', $rawMobiles, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $mobiles = [];
        foreach ($parts as $part) {
            $mobile = normalize_msisdn((string)$part);
            if ($mobile !== null) $mobiles[] = $mobile;
        }
        $mobiles = array_values(array_unique($mobiles));
        set_setting('registration_mode', $mode);
        set_setting('registration_admin_mobiles', implode("\n", $mobiles));
        set_setting('registration_sms_sender_user_id', (string)max(1, (int)($_POST['registration_sms_sender_user_id'] ?? 1)));
        audit((int)$me['id'], 'settings.registration_update', 'mode=' . $mode . ' admin_mobile_count=' . count($mobiles));
        flash('success', 'تنظیمات ثبت‌نام ذخیره شد.');
    }

    if ($do === 'twofa_limits') {
        // Empty = the server's default. Anything out of range changes nothing at all.
        $values = [];
        $invalid = false;
        foreach (TWOFA_LIMITS as $kind => [, , , $low, $high]) {
            foreach (["twofa_{$kind}_max" => [$low, $high], "twofa_{$kind}_window_minutes" => [1, TWOFA_LIMIT_MAX_MINUTES]] as $key => [$min, $max]) {
                $raw = trim(from_persian_digits((string)($_POST[$key] ?? '')));
                $values[$key] = $raw === '' ? '' : (string)(int)$raw;
                $invalid = $invalid || ($raw !== '' && (!ctype_digit($raw) || (int)$raw < $min || (int)$raw > $max));
            }
        }
        if ($invalid) {
            flash('error', 'محدودیت‌های ورود ذخیره نشد: یکی از عددها خارج از بازه‌ی مجاز است.');
        } else {
            foreach ($values as $key => $value) set_setting($key, $value);
            audit((int)$me['id'], 'settings.twofa_limits_update', urldecode(http_build_query($values, '', ' ')));
            flash('success', 'محدودیت‌های ورود دومرحله‌ای ذخیره شد.');
        }
    }

    if ($do === 'mobile_change') {
        $enabled = !empty($_POST['mobile_change_enabled']) ? '1' : '0';
        set_setting('mobile_change_enabled', $enabled);
        audit((int)$me['id'], 'settings.mobile_change_update', 'enabled=' . $enabled);
        flash('success', $enabled === '1' ? 'تغییر شماره موبایل توسط کاربران فعال شد.' : 'تغییر شماره موبایل توسط کاربران غیرفعال شد.');
    }

    if ($do === 'onboarding') {
        $enabled = !empty($_POST['onboarding_enabled']) ? '1' : '0';
        $videoUrl = trim((string)($_POST['onboarding_video_url'] ?? ''));
        $videoTitle = mb_substr(trim((string)($_POST['onboarding_video_title'] ?? '')), 0, 160, 'UTF-8');
        if ($videoUrl !== '' && filter_var($videoUrl, FILTER_VALIDATE_URL) === false) {
            flash('error', 'لینک ویدیوی آموزش معتبر نیست.');
        } else {
            set_setting('onboarding_enabled', $enabled);
            set_setting('onboarding_video_url', $videoUrl);
            set_setting('onboarding_video_title', $videoTitle);
            audit((int)$me['id'], 'settings.onboarding_update', 'enabled=' . $enabled . ' has_video=' . ($videoUrl !== '' ? '1' : '0'));
            flash('success', 'تنظیمات شروع کار ذخیره شد.');
        }
    }

    if ($do === 'notifications') {
        foreach (NOTIFICATION_EVENTS as $event => $_label) {
            foreach (NOTIFICATION_CHANNELS as $channel) {
                notification_set_channel($event, $channel, !empty($_POST['notify'][$event][$channel]), (int)$me['id']);
            }
        }
        $emailFrom = trim((string)($_POST['notification_email_from'] ?? ''));
        if ($emailFrom !== '' && filter_var($emailFrom, FILTER_VALIDATE_EMAIL) === false) {
            flash('error', 'ایمیل فرستنده اعلان معتبر نیست؛ تنظیم کانال‌ها ذخیره شد ولی ایمیل فرستنده تغییر نکرد.');
        } else {
            set_setting('notification_email_from', $emailFrom);
            flash('success', 'تنظیمات مرکز اعلان‌ها ذخیره شد.');
        }
    }

    if ($do === 'contact') {
        set_setting('contact_address',     trim($_POST['contact_address'] ?? ''));
        set_setting('contact_phone',       trim($_POST['contact_phone'] ?? ''));
        set_setting('contact_email',       trim($_POST['contact_email'] ?? ''));
        // The office pin on the contact-page map; a value that isn't a coordinate is saved as empty
        // (the map then searches the address instead).
        foreach (['contact_map_lat' => 90, 'contact_map_lng' => 180] as $key => $limit) {
            $coord = trim(from_persian_digits((string)($_POST[$key] ?? '')));
            set_setting($key, is_numeric($coord) && abs((float)$coord) <= $limit ? $coord : '');
        }
        set_setting('legal_company_name',  trim($_POST['legal_company_name'] ?? ''));
        set_setting('legal_registration_no', trim(from_persian_digits((string)($_POST['legal_registration_no'] ?? ''))));
        set_setting('legal_national_id',   trim(from_persian_digits((string)($_POST['legal_national_id'] ?? ''))));
        $refundDays = (int) from_persian_digits((string)($_POST['legal_refund_processing_days'] ?? ''));
        set_setting('legal_refund_processing_days', $refundDays > 0 ? (string)$refundDays : '');
        set_setting('telegram_bot_token',  trim($_POST['telegram_bot_token'] ?? ''));
        set_setting('telegram_chat_id',    trim($_POST['telegram_chat_id'] ?? ''));
        audit((int)$me['id'], 'settings.contact_update');
        flash('success', 'تنظیمات تماس با ما ذخیره شد.');
    }

    if ($do === 'telegram_bot') {
        set_setting('telegram_bot_allowed_chats', trim($_POST['telegram_bot_allowed_chats'] ?? ''));
        audit((int)$me['id'], 'settings.telegram_bot_update');
        flash('success', 'تنظیمات ربات فاکتور تلگرام ذخیره شد.');
    }

    if ($do === 'telegram_bot_regen_secret') {
        set_setting('telegram_webhook_secret', bin2hex(random_bytes(24)));
        audit((int)$me['id'], 'settings.telegram_webhook_secret_regen');
        flash('success', 'رمز وب‌هوک تازه ساخته شد — حتماً دستور setWebhook زیر را دوباره اجرا کنید تا تلگرام رمز جدید را بداند.');
    }

    if ($do === 'zarinpal' || $do === 'payment') {
        if (impersonation_guard_post('gateway.config')) {
            redirect('/settings.php');
        }
        $gateway = (string)($_POST['payment_default_gateway'] ?? 'zarinpal');
        if (!in_array($gateway, ['zarinpal', 'sep'], true)) {
            $gateway = 'zarinpal';
        }
        $terminal = preg_replace('/\D/', '', from_persian_digits(trim((string)($_POST['sep_terminal_id'] ?? '')))) ?? '';
        if ($terminal !== '' && !preg_match('/^\d{4,15}$/', $terminal)) {
            flash('error', 'شماره ترمینال سامان باید فقط عدد و بین ۴ تا ۱۵ رقم باشد.');
            redirect('/settings.php');
        }
        $sepCallback = rtrim(trim((string)($_POST['sep_callback_url'] ?? '')), '/');
        if (!sep_callback_url_acceptable($sepCallback)) {
            flash('error', 'آدرس بازگشت سامان باید با https شروع شود و نام سایت داشته باشد.');
            redirect('/settings.php');
        }
        $expiryRaw = trim(from_persian_digits((string)($_POST['sep_token_expiry_min'] ?? '')));
        $expiry = '';
        if ($expiryRaw !== '') {
            if (!ctype_digit($expiryRaw)) {
                flash('error', 'مدت اعتبار توکن سامان باید عدد باشد.');
                redirect('/settings.php');
            }
            $expiryN = (int)$expiryRaw;
            if ($expiryN < 20 || $expiryN > 3600) {
                flash('error', 'مدت اعتبار توکن سامان باید بین ۲۰ و ۳۶۰۰ دقیقه باشد، یا خالی بماند.');
                redirect('/settings.php');
            }
            $expiry = (string)$expiryN;
        }
        set_setting('payment_default_gateway', $gateway);
        set_setting('sep_terminal_id', $terminal);
        set_setting('sep_callback_url', $sepCallback);
        set_setting('sep_token_expiry_min', $expiry);
        set_setting('zarinpal_merchant_id',   trim($_POST['zarinpal_merchant_id'] ?? ''));
        set_setting('zarinpal_callback_url',  rtrim(trim($_POST['zarinpal_callback_url'] ?? ''), '/'));
        set_setting('zarinpal_sandbox',       !empty($_POST['zarinpal_sandbox']) ? '1' : '0');
        set_setting('min_credit_purchase',    (string)max(1, (int)($_POST['min_credit_purchase'] ?? 100000)));
        set_setting('sms_count_packages',     implode(',', array_filter(array_map('intval', explode(',', str_replace('،', ',', from_persian_digits((string)($_POST['sms_count_packages'] ?? ''))))), static fn(int $n): bool => $n > 0)));
        audit((int)$me['id'], 'settings.payment_update', 'gateway=' . $gateway);
        $warn = ($gateway === 'sep' && $terminal === '') ? ' تا وقتی شماره ترمینال خالی است و در env هم نیست، پرداخت سامان شروع نمی‌شود.' : '';
        flash('success', 'تنظیمات پرداخت ذخیره شد.' . $warn);
    }

    if ($do === 'audit_retention') {
        $httpDays = max(1, min(3650, (int)($_POST['audit_http_retention_days'] ?? 90)));
        $securityDays = max(1, min(3650, (int)($_POST['audit_security_retention_days'] ?? 365)));
        set_setting('audit_http_retention_days', (string)$httpDays);
        set_setting('audit_security_retention_days', (string)$securityDays);
        audit((int)$me['id'], 'settings.audit_retention_update', 'http_days=' . $httpDays . ' security_days=' . $securityDays);
        flash('success', 'Retention لاگ‌ها ذخیره شد. این مقدار روی لاگ‌های جدید اعمال می‌شود؛ TTL لاگ‌های قبلی طبق زمان انقضای ذخیره‌شده‌ی خودشان ادامه پیدا می‌کند.');
    }

    redirect('/settings.php');
}

require __DIR__ . '/../app/views/header.php';
?>
<div class="card">
  <h2>ارسال</h2>
  <p class="hint">داتیس رایان گستر ایرانیان با فراخوانی REST API خود سامانه‌ی مرکزی پیامک ارسال می‌کند.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="general">
    <div class="form-row">
      <label>آدرس پایه‌ی API
        <input type="text" name="api_base_url" value="<?= e(setting('api_base_url', '')) ?>" placeholder="https://rest.example.com" class="ltr">
        <?php $effectiveApiBase = backend_api_base_url(); ?>
        <div class="hint">فقط آدرس اصلی سرور سامانه‌ی مرکزی را بنویسید. ارسال پیام: <span class="num ltr"><?= e(($effectiveApiBase ?: '{base}') . '/api/messages/send') ?></span> — ساخت حساب کاربران: <span class="num ltr"><?= e(($effectiveApiBase ?: '{base}') . '/api/users/') ?></span>. اگر ساخت حساب خطای 404 بدهد، سروری که این‌جا نوشته شده سرویس ساخت حساب را ندارد.</div>
      </label>
      <label>خط ارسال‌کننده‌ی پیش‌فرض (خط سامانه)
        <input type="text" name="default_originator" value="<?= e(setting('default_originator', '')) ?>" class="ltr">
        <div class="hint">فقط برای کد یکبارمصرف (OTP)، ورود دومرحله‌ای و پیام‌های سامانه به کاربران استفاده می‌شود. کد ورود و هشدار اعتبار کم هم از همین خط می‌روند، مگر در <a href="/admin/system-account">حساب پیامک سامانه</a> خط جدایی تعیین شده باشد. کاربران نمی‌توانند با این خط پیامک بفرستند؛ هر کاربر تا وقتی از صفحه‌ی «شماره‌ها» خطی به او تخصیص داده نشود، امکان ارسال ندارد.</div>
      </label>
    </div>
    <button class="btn btn-primary">ذخیره‌ی تنظیمات</button>
  </form>
</div>

<div class="card">
  <h2>ثبت‌نام کاربران</h2>
  <p class="hint">شماره‌های مدیر پس از تأیید OTP کاربر، پیامک درخواست جدید دریافت می‌کنند.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="registration">
    <div class="form-row">
      <label>حالت ثبت‌نام
        <select name="registration_mode">
          <option value="closed"<?= registration_mode()==='closed'?' selected':'' ?>>بسته</option>
          <option value="approval"<?= registration_mode()==='approval'?' selected':'' ?>>با تأیید مدیر</option>
          <option value="auto_after_otp"<?= registration_mode()==='auto_after_otp'?' selected':'' ?>>خودکار بعد از OTP</option>
        </select>
      </label>
      <label>شناسه کاربر سیستمی ارسال SMS
        <input type="number" min="1" name="registration_sms_sender_user_id" value="<?= (int)setting('registration_sms_sender_user_id','1') ?>" class="ltr">
      </label>
    </div>
    <label>شماره موبایل مدیران دریافت‌کننده اعلان
      <textarea name="registration_admin_mobiles" rows="4" class="ltr" placeholder="0912... هر خط یک شماره"><?= e(setting('registration_admin_mobiles','')) ?></textarea>
      <div class="hint">اگر خالی باشد، موبایل مدیران فعال داتیس رایان گستر ایرانیان به‌صورت خودکار استفاده می‌شود.</div>
    </label>
    <button class="btn btn-primary">ذخیره تنظیمات ثبت‌نام</button>
    <a class="btn btn-ghost" href="/registration-requests.php">مشاهده درخواست‌ها</a>
  </form>
</div>

<div class="card" id="twofa-limits">
  <h2>محدودیت‌های ورود دومرحله‌ای</h2>
  <p class="hint">کاربری که از حد بگذرد تا پایان مدت صبر می‌کند و تایمر صفحه‌ی ورود زمان باقی‌مانده را نشان می‌دهد. تغییر بلافاصله اعمال می‌شود، حتی برای کسانی که الان قفل‌اند. خانه‌ی خالی یعنی پیش‌فرض سرور.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="twofa_limits">
    <?php foreach (['resend' => ['درخواست کد پیامکی', 'درخواست'], 'verify' => ['وارد کردن کد', 'تلاش']] as $kind => [$title, $unit]):
      [$defaultMax, $defaultSeconds] = twofa_limit($kind, false); ?>
      <h3><?= e($title) ?></h3>
      <div class="form-row">
        <label>حداکثر تعداد (<?= e($unit) ?>)
          <input type="number" name="twofa_<?= $kind ?>_max" min="<?= TWOFA_LIMITS[$kind][3] ?>" max="<?= TWOFA_LIMITS[$kind][4] ?>" class="ltr" value="<?= e(setting_fresh("twofa_{$kind}_max", '') ?? '') ?>" placeholder="<?= $defaultMax ?>">
        </label>
        <label>در مدت (دقیقه)
          <input type="number" name="twofa_<?= $kind ?>_window_minutes" min="1" max="<?= TWOFA_LIMIT_MAX_MINUTES ?>" class="ltr" value="<?= e(setting_fresh("twofa_{$kind}_window_minutes", '') ?? '') ?>" placeholder="<?= max(1, (int)round($defaultSeconds / 60)) ?>">
        </label>
      </div>
    <?php endforeach; ?>
    <button class="btn btn-primary" type="submit">ذخیره</button>
  </form>
</div>

<div class="card" id="mobile-change">
  <h2>تغییر شماره موبایل</h2>
  <p class="hint">اگر فعال باشد، هر کاربر از «حساب کاربری» ← «امنیت» با کدی که به شماره‌ی فعلی‌اش پیامک می‌شود شماره‌ی خود را عوض می‌کند. مدیر در هر دو حالت می‌تواند شماره‌ی هر حساب را از صفحه‌ی «کاربران» عوض کند.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="mobile_change">
    <label style="display:flex;align-items:center;gap:8px;margin-bottom:14px">
      <input type="checkbox" name="mobile_change_enabled" value="1" <?= mobile_change_self_enabled() ? 'checked' : '' ?> style="width:auto;margin:0">
      کاربران بتوانند شماره موبایل خود را عوض کنند
    </label>
    <button class="btn btn-primary">ذخیره</button>
  </form>
</div>

<div class="card">
  <h2>شروع کار و Onboarding</h2>
  <p class="hint">راهنمای تکمیل حساب برای کاربران جدید. ویدیو کاملاً اختیاری است؛ تا وقتی لینکی وارد نکنید هیچ بخش ویدیویی به کاربر نمایش داده نمی‌شود.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="onboarding">
    <label style="display:flex;align-items:center;gap:8px">
      <input type="checkbox" name="onboarding_enabled" value="1" <?= setting('onboarding_enabled','1') !== '0' ? 'checked' : '' ?> style="width:auto;margin:0">
      نمایش راهنمای شروع کار برای کاربران
    </label>
    <div class="form-row" style="margin-top:14px">
      <label>عنوان ویدیو (اختیاری)
        <input type="text" maxlength="160" name="onboarding_video_title" value="<?= e(setting('onboarding_video_title','آموزش شروع کار با داتیس رایان گستر ایرانیان')) ?>">
      </label>
      <label>لینک ویدیو (اختیاری)
        <input type="url" name="onboarding_video_url" class="ltr" placeholder="https://..." value="<?= e(setting('onboarding_video_url','')) ?>">
        <div class="hint">خالی باشد، ویدیو اصلاً نمایش داده نمی‌شود.</div>
      </label>
    </div>
    <button class="btn btn-primary">ذخیره تنظیمات شروع کار</button>
  </form>
</div>

<div class="card">
  <h2>مرکز اعلان‌ها</h2>
  <p class="hint">برای هر رویداد تعیین کنید اعلان داخل پنل، SMS، Email یا Telegram ارسال شود. Panel به‌صورت پیش‌فرض روشن است؛ Email و Telegram تا وقتی تنظیمات لازم را نداشته باشند fail-open هستند و پنل را مختل نمی‌کنند.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="notifications">
    <div class="table-wrap">
      <table>
        <thead><tr><th>رویداد</th><th>Panel</th><th>SMS</th><th>Email</th><th>Telegram</th></tr></thead>
        <tbody>
        <?php foreach (NOTIFICATION_EVENTS as $event => $label): ?>
          <tr>
            <td><strong><?= e($label) ?></strong><div class="hint ltr"><?= e($event) ?></div></td>
            <?php foreach (NOTIFICATION_CHANNELS as $channel): ?>
              <td style="text-align:center"><input type="checkbox" name="notify[<?= e($event) ?>][<?= e($channel) ?>]" value="1" <?= notification_channel_enabled($event,$channel)?'checked':'' ?> style="width:auto"></td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="form-row" style="margin-top:14px">
      <label>Email فرستنده (اختیاری)
        <input type="email" name="notification_email_from" class="ltr" value="<?= e(setting('notification_email_from','')) ?>" placeholder="noreply@example.com">
      </label>
      <div class="hint">Telegram از Bot Token و Chat ID بخش «تماس با ما» استفاده می‌کند. Email فقط وقتی روی سرور PHP mail تنظیم باشد ارسال می‌شود.</div>
    </div>
    <button class="btn btn-primary">ذخیره تنظیمات اعلان‌ها</button>
    <a class="btn btn-ghost" href="/notifications.php">مشاهده اعلان‌های من</a>
  </form>
</div>

<div class="card">
  <h2>لاگ و Audit</h2>
  <p class="hint">لاگ درخواست‌های معمولی و رویدادهای امنیتی در MongoDB داخلی نگهداری می‌شوند. MongoDB روی هیچ پورت عمومی publish نمی‌شود. تغییر Retention فقط روی رویدادهای جدید اثر می‌گذارد.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="audit_retention">
    <div class="form-row">
      <label>Retention درخواست‌های HTTP (روز)
        <input type="number" name="audit_http_retention_days" min="1" max="3650" value="<?= (int)setting('audit_http_retention_days', '90') ?>">
        <div class="hint">پیش‌فرض: ۹۰ روز</div>
      </label>
      <label>Retention رویدادهای امنیتی و تغییرات (روز)
        <input type="number" name="audit_security_retention_days" min="1" max="3650" value="<?= (int)setting('audit_security_retention_days', '365') ?>">
        <div class="hint">ورود/خروج، تلاش ناموفق، تغییرات POST، تغییر رمز و تنظیمات. پیش‌فرض: ۳۶۵ روز</div>
      </label>
    </div>
    <button class="btn btn-primary">ذخیره Retention</button>
    <a class="btn btn-ghost" href="/logs.php">مشاهده لاگ‌ها</a>
  </form>
</div>

<div class="card">
  <h2>پرداخت آنلاین</h2>
  <?php
    $activePayGateway = payment_gateway_name();
    $sepCallbackEffective = sep_callback_url();
    $sepSiteUrl = sep_site_url_from_callback($sepCallbackEffective);
  ?>
  <p class="hint">درگاه فعال برای خرید جدید: <strong><?= e(payment_gateway_label($activePayGateway)) ?></strong>. آنچه اینجا ذخیره شود بر متغیرهای محیطی (<code class="kbd">.env</code>) اولویت دارد. فیلد خالی یعنی همان مقدار env، و اگر آن هم خالی باشد آدرس سایت از <code class="kbd">APP_URL</code> ساخته می‌شود.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="payment">
    <label>درگاه فعال
      <select name="payment_default_gateway">
        <option value="zarinpal" <?= $activePayGateway !== 'sep' ? 'selected' : '' ?>>زرین‌پال</option>
        <option value="sep" <?= $activePayGateway === 'sep' ? 'selected' : '' ?>>پرداخت الکترونیک سامان</option>
      </select>
    </label>
    <h3>پرداخت الکترونیک سامان</h3>
    <div class="form-row">
      <label>شماره ترمینال (TerminalId)
        <input type="text" name="sep_terminal_id" value="<?= e(setting('sep_terminal_id', '')) ?>" inputmode="numeric" class="ltr" placeholder="12345678">
      </label>
      <label>آدرس بازگشت (Callback URL)
        <input type="text" name="sep_callback_url" value="<?= e(setting('sep_callback_url', '')) ?>" placeholder="https://panel.example.com/sep-callback.php" class="ltr">
        <div class="hint">خالی باشد همان <span class="ltr"><?= e($sepCallbackEffective) ?></span> استفاده می‌شود.</div>
      </label>
    </div>
    <label>مدت اعتبار توکن (دقیقه)
      <input type="number" name="sep_token_expiry_min" min="20" max="3600" value="<?= e(setting('sep_token_expiry_min', '')) ?>" placeholder="20">
      <div class="hint">خالی یعنی ۲۰ دقیقه، همان پیش‌فرض سامان. مجاز: ۲۰ تا ۳۶۰۰.</div>
    </label>
    <p class="hint">این مقدارها را در فرم پذیرندگی سامان ثبت کنید. آدرس سایت باید با https شروع شود و مسیر اضافه نداشته باشد:</p>
    <ul class="hint">
      <li>آدرس سایت: <span class="ltr"><?= e($sepSiteUrl !== '' ? $sepSiteUrl : '— ابتدا APP_URL یا آدرس بازگشت https را تنظیم کنید') ?></span></li>
      <li>آدرس کال‌بک: <span class="ltr"><?= e($sepCallbackEffective) ?></span></li>
      <li>پورت کال‌بک: ۴۴۳</li>
      <li>آی‌پی سرور: آی‌پی عمومی خروجی همین سرور (همان سروری که توکن می‌گیرد و تراکنش را تأیید می‌کند). بدون ثبت آن، دریافت توکن با خطای ۸ و تأیید با خطای ۱۰۶- رد می‌شود.</li>
    </ul>
    <h3>زرین‌پال</h3>
    <div class="form-row">
      <label>Merchant ID زرین‌پال
        <input type="text" name="zarinpal_merchant_id" value="<?= e(setting('zarinpal_merchant_id', '')) ?>" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" class="ltr">
      </label>
      <label>آدرس بازگشت (Callback URL)
        <input type="text" name="zarinpal_callback_url" value="<?= e(setting('zarinpal_callback_url', '')) ?>" placeholder="https://panel.example.com/zarinpal-callback.php" class="ltr">
        <div class="hint">خالی بگذارید تا از آدرس فعلی سایت به‌طور خودکار ساخته شود.</div>
      </label>
    </div>
    <label style="display:flex;align-items:center;gap:8px">
      <input type="checkbox" name="zarinpal_sandbox" value="1" <?= setting('zarinpal_sandbox','0') === '1' ? 'checked' : '' ?> style="width:auto;margin:0">
      حالت آزمایشی زرین‌پال (Sandbox) — برای تست بدون پرداخت واقعی. سامان سندباکس عمومی ندارد.
    </label>
    <div class="form-row" style="margin-top:14px">
      <label>حداقل مبلغ خرید اعتبار (ریال، پیش از ارزش افزوده)
        <input type="number" name="min_credit_purchase" value="<?= (int)setting('min_credit_purchase','100000') ?>" min="1">
      </label>
      <label>تعدادهای پیشنهادی خرید پیامک (با ویرگول جدا کنید)
        <input type="text" name="sms_count_packages" value="<?= e(setting('sms_count_packages', CREDIT_PURCHASE_DEFAULT_PACKAGES)) ?>" class="ltr" placeholder="<?= CREDIT_PURCHASE_DEFAULT_PACKAGES ?>">
      </label>
    </div>
    <p class="hint">مشتری تعداد پیامک را وارد می‌کند. «تعداد × تعرفه‌ی همراه اول مشتری» به ریال به اعتبارش اضافه می‌شود و ارزش افزوده و درآمد عمومی دولت (هر پیامک <?= to_persian_digits((string)CREDIT_PURCHASE_PUBLIC_REVENUE_RIAL) ?> ریال) به فاکتور اضافه می‌شود. حداقل تعداد از تقسیم حداقل مبلغ بر تعرفه‌ی مشتری به دست می‌آید، مگر اینکه در صفحه‌ی خود کاربر «حداقل تعداد خرید» جدا تعیین شده باشد. تعرفه‌ی هر پیامک در صفحه‌ی «تعرفه‌ی پیامک» به ریال تعیین می‌شود.</p>
    <button class="btn btn-primary">ذخیره‌ی تنظیمات پرداخت</button>
  </form>
</div>

<div class="card">
  <h2>تماس با ما</h2>
  <p class="hint">مشخصات زیر در صفحه‌های عمومی <a href="/contact" target="_blank">تماس با ما</a>، <a href="/terms" target="_blank">قوانین</a>، <a href="/privacy" target="_blank">حریم خصوصی</a> و <a href="/refund" target="_blank">بازگشت وجه</a> نمایش داده می‌شوند؛ فیلد خالی نمایش داده نمی‌شود. Token و Chat ID نیز از اینجا قابل تنظیم هستند.</p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="contact">
    <div class="form-row">
      <label>نام حقوقی ارائه‌دهنده (شخص یا شرکت)
        <input type="text" name="legal_company_name" maxlength="190" value="<?= e(setting('legal_company_name', '')) ?>" placeholder="مثلاً: شرکت ... (سهامی خاص)">
      </label>
      <label>ایمیل رسمی
        <input type="email" name="contact_email" maxlength="190" class="ltr" value="<?= e(setting('contact_email', '')) ?>">
      </label>
    </div>
    <div class="form-row">
      <label>شماره ثبت شرکت
        <input type="text" name="legal_registration_no" maxlength="40" class="ltr" value="<?= e(setting('legal_registration_no', '')) ?>">
      </label>
      <label>شناسه ملی شرکت
        <input type="text" name="legal_national_id" maxlength="20" class="ltr" inputmode="numeric" value="<?= e(setting('legal_national_id', '')) ?>">
      </label>
    </div>
    <div class="form-row">
      <label>مهلت واریز بازگشت وجه (روز کاری)
        <input type="number" name="legal_refund_processing_days" min="1" max="60" class="ltr" value="<?= e((string) setting('legal_refund_processing_days', '')) ?>" placeholder="10">
        <span class="hint">در صفحه‌ی بازگشت وجه نمایش داده می‌شود؛ خالی = ۱۰ روز کاری.</span>
      </label>
    </div>
    <div class="form-row">
      <label>آدرس (هر خط یک آدرس)
        <textarea name="contact_address" rows="3"><?= e(setting('contact_address', '')) ?></textarea>
      </label>
      <label>تلفن (هر خط یک شماره)
        <textarea name="contact_phone" rows="3" class="ltr"><?= e(setting('contact_phone', '')) ?></textarea>
      </label>
    </div>
    <div class="form-row">
      <label>عرض جغرافیایی دفتر (Latitude)
        <input type="text" name="contact_map_lat" maxlength="20" class="ltr" inputmode="decimal" value="<?= e(setting('contact_map_lat', '')) ?>" placeholder="35.6997">
        <span class="hint">برای نشان دادن دقیق دفتر روی نقشه‌ی صفحه‌ی تماس با ما: در Google Maps روی محل دفتر کلیک راست کنید و دو عدد نمایش‌داده‌شده را اینجا وارد کنید. با مختصات، نقشه‌ی OpenStreetMap با پین دفتر مستقیم نمایش داده می‌شود؛ خالی = نقشه‌ی Google فقط با کلیک بازدیدکننده باز می‌شود و نشانی اول را جست‌وجو می‌کند.</span>
      </label>
      <label>طول جغرافیایی دفتر (Longitude)
        <input type="text" name="contact_map_lng" maxlength="20" class="ltr" inputmode="decimal" value="<?= e(setting('contact_map_lng', '')) ?>" placeholder="51.4144">
        <span class="hint">با وارد کردن هر دو عدد، دکمه‌های مسیریابی «نشان» و «بلد» هم اضافه می‌شوند.</span>
      </label>
    </div>
    <div class="form-row">
      <label>Bot Token تلگرام
        <input type="text" name="telegram_bot_token" value="<?= e(setting('telegram_bot_token', '')) ?>" placeholder="123456789:AAExampleTokenFromBotFather" class="ltr">
        <div class="hint">توکن در Audit Log به‌صورت REDACTED ثبت می‌شود.</div>
      </label>
      <label>Chat ID
        <input type="text" name="telegram_chat_id" value="<?= e(setting('telegram_chat_id', '')) ?>" placeholder="123456789" class="ltr">
      </label>
    </div>
    <button class="btn btn-primary">ذخیره‌ی تنظیمات تماس با ما</button>
  </form>
</div>

<div class="card">
  <h2>ربات تلگرام فاکتور / لیست قیمت</h2>
  <p class="hint">
    با فرستادن دستور <code class="kbd">/invoice</code> به ربات (چه در چت خصوصی، چه از داخل یک گروه که ربات در آن عضو است)
    همان قالب فاکتور تنظیم‌شده در <a href="/price-quote.php">فاکتور / لیست قیمت</a> به‌صورت PDF ساخته و همان‌جا ارسال می‌شود.
    برای سفارشی‌سازی یک‌بارهٔ ردیف‌ها یا تاریخ، هر خط را به شکل <code class="kbd">برچسب: مقدار</code> زیر دستور اضافه کنید — مثال:
  </p>
  <pre style="background:var(--surface-2);border:1px solid var(--line);border-radius:10px;padding:10px 14px;font-size:12px;direction:ltr;text-align:left;white-space:pre-wrap">/invoice
شماره: ELL-1405-002
تاریخ: 1405/07/05
ردیف: پیامک تبلیغاتی | ارسال عمومی | هر پیامک | 120
ردیف: پیامک بین‌المللی | ارسال برون‌مرزی | هر پیامک | 900
نکته: این قیمت‌ها شامل مالیات نمی‌شود.</pre>
  <p class="hint">هر خط ناشناخته نادیده گرفته می‌شود؛ بدون هیچ خط اضافه‌ای، همان ردیف‌ها و مشخصاتی که در «فاکتور / لیست قیمت» ذخیره کرده‌اید عیناً به PDF تبدیل می‌شود.</p>

  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="telegram_bot">
    <label>Chat ID های مجاز برای اجرای دستور (با کاما یا خط جدید جدا کنید)
      <textarea name="telegram_bot_allowed_chats" rows="2" class="ltr" placeholder="123456789, -1009876543210"><?= e(setting('telegram_bot_allowed_chats', '')) ?></textarea>
      <div class="hint">خالی بماند یعنی فقط همان Chat ID بالا (بخش «تماس با ما») مجاز است. Chat ID یک گروه با علامت منفی شروع می‌شود؛ آن را با فوروارد یک پیام از گروه به <a href="https://t.me/userinfobot" target="_blank" rel="noopener">userinfobot@</a> یا مشابه آن پیدا کنید.</div>
    </label>
    <button class="btn btn-primary">ذخیره‌ی تنظیمات ربات</button>
  </form>

  <div class="hint" style="margin-top:14px">
    <strong>راه‌اندازی یک‌باره‌ی وب‌هوک:</strong> رمز وب‌هوک را بسازید، سپس دستور زیر را (با جای‌گذاری Bot Token) یک‌بار در ترمینال اجرا کنید تا تلگرام آدرس این سرور را برای دریافت پیام‌ها بشناسد.
  </div>
  <pre style="background:#151a24;color:#d8deea;border-radius:10px;padding:10px 14px;font-size:11.5px;direction:ltr;text-align:left;white-space:pre-wrap;margin-top:6px">curl "https://api.telegram.org/bot&lt;BOT_TOKEN&gt;/setWebhook" \
  -d "url=<?= e(rtrim(app_url(), '/')) ?>/telegram-webhook.php" \
  -d "secret_token=<?= e(setting('telegram_webhook_secret', '') ?: '—هنوز ساخته نشده—') ?>"</pre>
  <form method="post" style="margin-top:10px" onsubmit="return confirm('رمز وب‌هوک عوض می‌شود و باید دوباره setWebhook را اجرا کنید. ادامه می‌دهید؟')">
    <?= csrf_field() ?>
    <input type="hidden" name="do" value="telegram_bot_regen_secret">
    <button class="btn btn-ghost"><?= setting('telegram_webhook_secret', '') ? 'ساخت رمز وب‌هوک جدید' : 'ساخت رمز وب‌هوک' ?></button>
  </form>
</div>

<div class="card">
  <h2>دریافت پیامک و گزارش تحویل</h2>
  <p>نیازی به تنظیم چیزی در اینجا نیست — پیامک‌های دریافتی و به‌روزرسانی‌های وضعیت تحویل به‌طور خودکار از طریق اندپوینت‌های خود سامانه‌ی مرکزی وارد پایگاه‌داده‌ی مشترک می‌شوند. داتیس رایان گستر ایرانیان فقط جدول‌های <code class="kbd">inbound_message</code> و <code class="kbd">outbound_message</code> را می‌خواند.</p>
</div>
<?php require __DIR__ . '/../app/views/footer.php'; ?>